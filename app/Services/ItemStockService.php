<?php

namespace App\Services;

use App\Services\Nexus\StockInSync;
use App\Services\Stock\ItemNameBridge;
use App\Services\Stock\JntReturnedSource;
use App\Services\Stock\ReturnedResult;
use App\Services\Stock\ReturnedSource;
use App\Services\Stock\ReturnedSources;
use App\Support\ItemBaseKey;
use App\Support\ItemLifecycle;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ItemStockService — stock gauge, DOI, order qty, category at item value para sa /item (GET /item/stock).
 *
 * Bawat input = isang grouped query; ang pagsasama sa base key (ItemBaseKey::key) ay sa PHP, sa
 * grouped rows lang. Spec: docs/specs/003-stock-doi-category.md.
 *
 *   stock_raw = natanggap mula START − umalis mula START;  stock = max(0, stock_raw)
 *     natanggap = Nexus stock-in (nexus_stock_ins) + returned (J&T o Nexus RTS) kapag naka-configure ang Nexus;
 *     kung hindi (walang services.nexus.token), ang dating PO received_qty.
 *   order_qty = max(0, ceil(hold + upd × (lead + palugit) − incoming − stock))
 *   doi       = round((stock + incoming − hold) × days / units, 1)  — ito ang ginagamit sa kulay at order_by
 *
 * Bawat base item ay may lifecycle (ItemLifecycle, as-of = end date) at dalawang result set,
 * `normal` (palugit at velocity ng lifecycle) at `lugi` (palugit_lugi, 14-day) — ang page ang pumipili
 * gamit ang kita. Spec: docs/specs/004-lifecycle-restock.md.
 */
class ItemStockService
{
    private const DEFAULT_LEAD   = 7;
    private const DEMAND_DAYS    = 14;
    private const SCALING_DAYS   = 7;
    private const NEAR_ZERO      = 0.5;
    private const FIRST_DATES_TTL = 43200;
    /** Default palugit (araw) bawat lifecycle; ang supply_settings (palugit_*) ang nananalo. */
    private const PALUGIT_DEFAULTS = ['new' => 3, 'scaling' => 14, 'consistent' => 10, 'active' => 7, 'declining' => 0, 'lugi' => 3];
    private const START_SETTING  = 'item_stock_start';
    private const OPEN_PO_STATUSES = ['ordered', 'delivered'];
    /** Ilang segundo ang cache ng Nexus stock inputs (shipped, returned, stock-in). */
    private const INPUTS_TTL     = 900;
    /** Habang nagpapainit (warmInputs): {keys, busy}; null = karaniwang page call. */
    private ?array $warming = null;
    /** Ang host ng key habang nagpapainit (Company::host()); null = Company::host() din (spec 368). */
    private ?string $hostOverride = null;
    /** Habang nagpapainit: ilan sa huling saradong araw ang kukuwentahin ulit (gabi-gabi: 7). */
    private int $refreshClosed = 0;
    /** Lampas dito mula sa huling matagumpay na sync = luma (3 oras). */
    public const STALE_SECONDS   = 10800;
    /** Ang mga "remaining" ng isang item na hindi lalayo nang higit dito sa pinakabago ay iisang takbo ng sync. */
    private const SAME_RUN_SECONDS = 3600;

    /** @return array<string,mixed> */
    public function build(string $start, string $end, bool $withCeoValue): array
    {
        // Spec 409: warming (stock:warm, every 10 minutes) skips the hold read: its result is thrown away, and production's
        // slow log showed it there every ~10 min (8-26 s; the statement of /jnt/supply's holds: by item name, no J&T row,
        // last month's 1st to today). Its item keys only joined the names matched to Nexus ($likhaKeys below), and a hold's
        // item is an item of the orders anyway (firstDates: every order up to today; demand: the last 14 days' orders not
        // cancelled, which a hold is not). A key only a hold would give (a name like "2 x 3 x Soap", keyed from its base by
        // the hold read and from the whole name by the others) can only change which moves key is warmed, never a number:
        // a page call reads everything with its own keys.
        $hold   = $this->warming !== null ? [] : $this->holdByBase($start, $end);
        $demand = $this->demandByBase($end);

        $stockStart = $this->stockStart();
        $ready      = $stockStart !== null;
        $incoming   = $this->incomingByKey();
        $settings   = $this->settingsByKey();
        $category   = $this->categoryByKey();
        $firstDate  = $this->firstDates($end);

        // Naka-configure ang Nexus: stock = Nexus stock-in + returned − shipped. Kung hindi: ang dating PO-received.
        $nexus = StockInSync::configured();
        $src   = null;
        if ($nexus) {
            $likhaKeys = array_merge(array_keys($hold), array_keys($demand), array_keys($incoming),
                                     array_map('strval', array_keys($category)), array_map('strval', array_keys($firstDate)));
            $src      = $this->nexusStock($stockStart, $likhaKeys);
            $left     = $src['left'];
            $received = $src['stock_in'];
        } else {
            $left     = $ready ? $this->leftByBase($stockStart) : [];
            $received = $ready ? $this->receivedByKey($stockStart) : [];
        }

        $keys = array_unique(array_merge(
            array_keys($hold), array_keys($demand), array_keys($left['units'] ?? []),
            array_keys($received), array_keys($incoming), array_map('strval', array_keys($category)),
            $src ? array_keys($src['returned'] ?? []) : []
        ));
        sort($keys);

        $endDay    = Carbon::parse($end, 'Asia/Manila')->startOfDay();
        // Spec 404: warming (stock:warm) keeps only the cached inputs above and throws this result away, so it skips the
        // two order reads below that feed nothing it keeps (the lifecycle counts and the item values).
        $life      = $this->warming !== null ? [] : $this->lifecycleInputs($end);
        $palugit   = $this->palugitDefaults();
        $items     = [];
        $notInNexus = [];
        foreach ($keys as $k) {
            $holdUnits = (int) ($hold[$k]['units'] ?? 0);
            $inc       = (int) ($incoming[$k] ?? 0);
            $lead      = $settings[$k]['lead'] ?? self::DEFAULT_LEAD;

            // 14-day: 003's rule. 7-day: units ng huling 7 araw ÷ 7 (Scaling lang; ang mas malaki sa dalawa ang gamit).
            $v14 = ['units' => 0, 'days' => 1];
            if (isset($demand[$k]) && $demand[$k]['units'] > 0) {
                $first = Carbon::parse($demand[$k]['first'], 'Asia/Manila')->startOfDay();
                $v14   = ['units' => $demand[$k]['units'],
                          'days'  => max(1, min(self::DEMAND_DAYS, (int) $first->diffInDays($endDay) + 1))];
            }
            $v7 = ['units' => $demand[$k]['units7'] ?? 0, 'days' => 7];

            [$lifecycle, $auto] = $this->lifecycleOf($k, $life, $firstDate, $end, $settings[$k]['lifecycle_override'] ?? null);
            $override = $settings[$k]['palugit_override'] ?? null;
            $pal = fn (string $lc) => $override ?? $palugit[$lc] ?? $palugit['active'];

            $gated = in_array($lifecycle, ['scaling', 'consistent'], true);
            $ctx   = [
                'ready' => $ready, 'hold' => $holdUnits, 'inc' => $inc, 'lead' => $lead, 'endDay' => $endDay,
                'lifecycle' => $lifecycle, 'upd14' => $v14['units'] / $v14['days'], 'upd14_days' => $v14['days'],
                'stock' => null,
            ];
            $stock = null;
            $raw   = null;
            if ($ready && $nexus && !isset($src['start'][$k])) {
                // Walang Nexus stock-in kailanman: walang numero ng stock; ang i-order ay kinukuwenta sa 0 at may marka.
                // Kapag WALANG kahit isang tumutugmang Nexus name (hindi pa na-sync, o lahat hindi tugma), hindi ito
                // "Not in Nexus" ng bawat item: stock_unknown ang dahilan.
                $ctx['stock'] = 0;
                if (($src['match_state'] ?? 'ok') === 'ok') $notInNexus[$k] = true;
            } elseif ($ready) {
                $raw   = (int) ($received[$k] ?? 0) + (int) ($src['returned'][$k] ?? 0) - (int) ($left['units'][$k] ?? 0);
                $stock = max(0, $raw);
                $ctx['stock'] = $stock;
            }

            // Scaling: ang mas malaki sa 7-day at 14-day; tie = parehong numero.
            $vNormal = $lifecycle === 'scaling' && $v7['units'] / $v7['days'] > $v14['units'] / $v14['days'] ? $v7 : $v14;
            $normal = $this->restockSet($ctx, $vNormal, $pal($lifecycle));
            $lugi   = $gated ? $this->restockSet($ctx, $v14, $pal('lugi')) : $normal;

            $variants = array_keys(($hold[$k]['variants'] ?? []) + ($demand[$k]['variants'] ?? []));
            sort($variants);

            $items[$k] = [
                'name'             => $hold[$k]['name'] ?? $demand[$k]['name'] ?? $left['names'][$k] ?? $src['names'][$k] ?? $k,
                'variants'         => $variants,
                'hold_units'       => $holdUnits,
                'incoming'         => $inc,
                'stock_raw'        => $ready ? $raw : null,
                'stock'            => $stock,
                'stock_needs_count' => $ready ? $raw !== null && $raw < 0 : null,
                'lead'             => $lead,
                'palugit_override' => $override,
                'category_id'      => $category[$k]['id'] ?? null,
                'category'         => $category[$k]['name'] ?? null,
                'lifecycle'        => $lifecycle,
                'lifecycle_label'  => ItemLifecycle::badge($lifecycle)[0],
                'lifecycle_auto'   => $auto,
                'gated'            => $gated,
                'normal'           => $normal,
                'lugi'             => $lugi,
            ];
            if ($nexus) $items[$k] += $this->nexusItemFields($k, $ready, $src, $left);
        }
        if ($nexus && $notInNexus) {
            $names = array_map(fn ($k) => $items[$k]['name'], array_keys($notInNexus));
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);
            $src['meta']['nexus']['not_in_nexus']       = $names;
            $src['meta']['nexus']['not_in_nexus_count'] = count($names);
        }

        return [
            'ok'          => true,
            'start'       => $start,
            'end_date'    => $end,
            'stock_ready' => $ready,
            'categories'  => $this->categories(),
            'items'       => $items ?: new \stdClass(),
            'values'      => ($this->warming !== null ? [] : $this->values($start, $end, $withCeoValue)) ?: new \stdClass(), // spec 404: as $life
            'stock_meta'  => $nexus ? $src['meta']
                : ['mode' => 'po_received', 'nexus' => ['configured' => false, 'previously_synced' => $this->nexusPreviouslySynced()]],
        ];
    }

    /**
     * Dagdag na fields ng isang item kapag Nexus ang stock: ang simula (unang Nexus stock-in), ang breakdown mula roon,
     * "Not in Nexus" kapag walang stock-in kailanman, at ang Nexus boxes na hindi pa nailalabas (display lang).
     */
    private function nexusItemFields(string $k, bool $ready, array $src, array $left): array
    {
        $returnedOk = $src['meta']['returned']['available'] === true;
        $start      = $src['start'][$k] ?? null;
        $inNexus    = $ready && $start !== null;
        $shipped    = (int) ($left['units'][$k] ?? 0);
        $returned   = (int) ($src['returned'][$k] ?? 0);
        $rem        = $src['remaining'][$k] ?? null;

        return [
            'stock_start'           => $inNexus ? $start : null,
            'not_in_nexus'          => $ready ? !$inNexus && ($src['match_state'] ?? 'ok') === 'ok' : null,
            // Walang tugmang Nexus name kahit isa: 'not_synced' (walang Nexus row) o 'no_matches'; null kapag may tugma.
            'stock_unknown'         => $ready && !$inNexus && ($src['match_state'] ?? 'ok') !== 'ok' ? $src['match_state'] : null,
            'stock_assumed_zero'    => $ready && !$inNexus,
            'stock_in'              => $inNexus ? (int) ($src['stock_in'][$k] ?? 0) : null,
            'returned'              => $inNexus && $returnedOk ? $returned : null,
            'shipped'               => $inNexus ? $shipped : null,
            'returned_over_shipped' => $inNexus && $returnedOk ? $returned > $shipped : null,
            'nexus_remaining'       => $rem['n'] ?? null,
            'nexus_remaining_as_of' => $rem['as_of'] ?? null,
            'nexus_remaining_stale' => $rem['stale'] ?? null,
            'nexus_remaining_mixed' => $rem['mixed'] ?? null,
        ];
    }

    /** Walang token pero may bakas ng naunang Nexus sync: ang page ay nagbababala (hindi tahimik). */
    private function nexusPreviouslySynced(): bool
    {
        if (Schema::hasTable('app_settings')
            && trim((string) DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey(StockInSync::LAST_SYNCED))->value('value')) !== '') {
            return true;
        }

        return Schema::hasTable(StockInSync::TABLE) && \App\Support\Company::table(StockInSync::TABLE)->exists();
    }

    /**
     * Stock inputs kapag Nexus, kada item mula sa sarili nitong simula = ang unang araw na may Nexus stock-in (pinakamaaga
     * sa lahat ng pangalang tumutugma rito):
     *   stock_in  = lahat ng Nexus stock-in pieces ng item (lahat ay mula sa simula),
     *   returned  = J&T Returned na signingtime mula sa simula, kahit kailan na-ship,
     *   shipped   = waybill na ang unang J&T submission ay mula sa simula.
     * Ang raw na aggregates ay naka-cache (15 min); ang pagtutugma at ang pagsala kada simula ay sa bawat request.
     *
     * @return array{left: array, stock_in: array<string,int>, start: array<string,string>, returned: array<string,int>, remaining: array, meta: array}
     */
    private function nexusStock(?string $stockStart, array $likhaKeys): array
    {
        $now  = Carbon::now('Asia/Manila');
        $set  = Schema::hasTable('app_settings')
            ? \App\Support\CompanySetting::many([StockInSync::LAST_SYNCED, StockInSync::LAST_ERROR, ReturnedSources::SETTING,
                                 StockInSync::UNCONFIRMED_EMPTY, StockInSync::DAILY_PASS])
            : [];
        $src  = app(ReturnedSources::class)->forSetting(array_key_exists(ReturnedSources::SETTING, $set) ? $set[ReturnedSources::SETTING] : null);

        $synced = null;
        $last   = trim((string) ($set[StockInSync::LAST_SYNCED] ?? ''));
        if ($last !== '') {
            try { $synced = Carbon::parse($last, 'Asia/Manila'); } catch (\Throwable $e) { $synced = null; }
        }
        $error = json_decode((string) ($set[StockInSync::LAST_ERROR] ?? ''), true);
        $error = is_array($error) && isset($error['kind'])
            ? ['at' => (string) ($error['at'] ?? ''), 'kind' => (string) $error['kind'], 'message' => (string) ($error['message'] ?? '')]
            : null;
        // Ang huling araw-araw na 7-day pass: {at, status}; ipinapakita lang kapag hindi ito natuloy.
        $dailyPass = json_decode((string) ($set[StockInSync::DAILY_PASS] ?? ''), true);
        $dailyPass = is_array($dailyPass) && isset($dailyPass['status'])
            ? ['at' => substr((string) ($dailyPass['at'] ?? ''), 0, 16), 'status' => (string) $dailyPass['status']]
            : null;

        $out = ['left' => ['units' => [], 'names' => []], 'stock_in' => [], 'start' => [], 'returned' => [], 'remaining' => [], 'meta' => []];
        $returnedMeta = ['setting' => $src['setting'], 'source' => $src['source']->key(), 'available' => null,
                         'warning' => $src['warning'], 'flags' => new \stdClass(), 'note' => null];
        $unmatched = [];
        $remainingAsOf = null;
        $syncKey = $synced?->format('YmdHis') ?? 'never';
        $host    = $this->hostOverride ?? \App\Support\Company::host();
        $today   = $now->toDateString();

        if ($stockStart !== null) {
            $in     = $this->cachedInputs("item_stock:stockin:v2:$host:$syncKey:$today", fn () => $this->stockInRows($today));
            $bridge = new ItemNameBridge($likhaKeys, new ItemAliasResolver());

            foreach ($in['stock_in'] as [$name, $firstDay, $pieces]) {
                $hit = $bridge->resolve($name);
                if ($hit['key'] !== null) {
                    $k = $hit['key'];
                    $out['stock_in'][$k] = ($out['stock_in'][$k] ?? 0) + $pieces;
                    $out['names'][$k] ??= $name;
                    if ($firstDay !== null && (!isset($out['start'][$k]) || $firstDay < $out['start'][$k])) $out['start'][$k] = $firstDay;
                    continue;
                }
                $nk = StockInSync::normalizeName($name);
                $unmatched[$nk] ??= ['name' => $name, 'pieces' => 0, 'ambiguous' => false];
                $unmatched[$nk]['pieces'] += $pieces;
                $unmatched[$nk]['ambiguous'] = $unmatched[$nk]['ambiguous'] || $hit['ambiguous'];
            }

            // Ang pinakamaagang simula ng isang TUMUTUGMANG item ang hangganan ng shipped at returned query.
            $lower = $out['start'] ? min($out['start']) : null;
            $out['match_state'] = $in['stock_in'] === [] ? 'not_synced' : ($lower === null ? 'no_matches' : 'ok');
            if ($lower !== null) {
                $moves = $this->moves($src['source'], $lower, $now, $host, $syncKey);
                $returnedMeta['flags_scope'] = 'all items, any date (not per item start)';
                foreach ($moves['shipped'] as [$name, $day, $cnt]) {
                    $raw = trim($name);
                    if ($raw === '' || $day === null) continue;
                    $p = ItemBaseKey::parse($raw);
                    if ($p['key'] === '' || !isset($out['start'][$p['key']]) || $day < $out['start'][$p['key']]) continue;
                    $out['left']['units'][$p['key']] = ($out['left']['units'][$p['key']] ?? 0) + $cnt * $p['qty'];
                    $out['left']['names'][$p['key']] ??= $p['base'];
                }

                $ret = ReturnedResult::fromArray($moves['returned']);
                $returnedMeta['available'] = $ret->available;
                $returnedMeta['flags']     = $moves['flags'] ?: ($ret->flags ?: new \stdClass());
                $returnedMeta['note']      = $ret->note;
                if (!$ret->available) {
                    $returnedMeta['warning'] ??= 'unavailable';
                }
                foreach (array_keys($ret->pieces) as $name) {
                    $k = $ret->likhaKeys ? (string) $name : $bridge->likhaKey((string) $name);
                    if ($k === null || $k === '' || !isset($out['start'][$k])) continue;
                    $n = $ret->since((string) $name, $out['start'][$k]);
                    if ($n > 0) $out['returned'][$k] = ($out['returned'][$k] ?? 0) + $n;
                }
            } else {
                $returnedMeta['available'] = true;
            }

            // Kada Likha key: ang pinakabagong remaining ng bawat pangalan; ang pangalang mas luma nang higit sa isang
            // oras kaysa sa pinakabago ng item (hal. pinalitang pangalan, nakatigil na) ay hindi idinadagdag.
            $byKey = [];
            foreach ($in['remaining'] as [$name, $remaining, $asOf]) {
                $k = $bridge->likhaKey($name);
                if ($k === null) continue;
                $byKey[$k][] = [$remaining, $asOf];
                if ($remainingAsOf === null || $asOf > $remainingAsOf) $remainingAsOf = $asOf;
            }
            foreach ($byKey as $k => $list) {
                $cut = Carbon::parse(max(array_column($list, 1)), 'Asia/Manila')->subSeconds(self::SAME_RUN_SECONDS)->format('Y-m-d H:i:s');
                $cur = array_values(array_filter($list, fn ($r) => $r[1] >= $cut));
                $oldest = min(array_column($cur, 1));
                $out['remaining'][$k] = [
                    'n'     => array_sum(array_column($cur, 0)),
                    'as_of' => substr($oldest, 0, 16),
                    'stale' => Carbon::parse($oldest, 'Asia/Manila')->diffInSeconds($now, true) > self::STALE_SECONDS,
                    'mixed' => count($cur) < count($list),
                ];
            }
        }

        usort($unmatched, fn ($a, $b) => [$b['pieces'], $a['name']] <=> [$a['pieces'], $b['name']]);
        $out['meta'] = [
            'mode'  => 'nexus',
            'nexus' => [
                'configured'      => true,
                'synced'          => $synced !== null,
                'last_synced_at'  => $synced?->format('Y-m-d H:i'),
                'stale'           => $synced !== null && $synced->diffInSeconds($now, true) > self::STALE_SECONDS,
                'last_error'      => $error,
                'token_problem'   => ($error['kind'] ?? null) === 'unauthorized',
                'unconfirmed_empty_days' => StockInSync::unconfirmedEmptyDays($set[StockInSync::UNCONFIRMED_EMPTY] ?? null),
                'daily_pass'      => $dailyPass,
                'remaining_as_of' => $remainingAsOf !== null ? substr($remainingAsOf, 0, 16) : null,
                'remaining_stale' => $remainingAsOf !== null
                    && Carbon::parse($remainingAsOf, 'Asia/Manila')->diffInSeconds($now, true) > self::STALE_SECONDS,
                'unmatched'       => array_values($unmatched),
                'unmatched_count' => count($unmatched),
                // ok | not_synced (walang Nexus row) | no_matches (may row, walang tumugma); null kapag walang start.
                'match_state'     => $out['match_state'] ?? null,
                // Pinupunan sa build(): ang mga item na walang Nexus stock-in kailanman.
                'not_in_nexus'    => [],
                'not_in_nexus_count' => 0,
            ],
            'returned' => $returnedMeta,
        ];

        return $out;
    }

    /**
     * Isang naka-cache na input (15 min). Isang kuwenta lang kahit sabay-sabay ang cold request: ang iba ay naghihintay sa
     * lock at kinukuha ang naitabi; lampas sa paghihintay, kinukuwenta na rin. Ang orasan ng paghihintay ay microtime.
     */
    private function cachedInputs(string $key, callable $compute): array
    {
        if ($this->warming !== null) return $this->warmInput($key, $compute);

        $hit = Cache::get($key);
        if (is_array($hit)) return $hit;

        $lock     = Cache::lock($key . ':lock', 120);
        $deadline = microtime(true) + max(0, (int) config('services.nexus.cold_wait', 15));
        while (!$lock->get()) {
            usleep(100000);
            $hit = Cache::get($key);
            if (is_array($hit)) return $hit;
            if (microtime(true) >= $deadline) return Cache::remember($key, self::INPUTS_TTL, $compute);
        }
        try {
            return Cache::remember($key, self::INPUTS_TTL, $compute);
        } finally {
            $lock->release();
        }
    }

    /**
     * Pagpapainit (stock:warm, o pagkatapos ng sync): kinukuwenta ulit at itinatabi kahit may laman pa, para hindi
     * lumipas ang TTL. Parehong lock ng page: kapag may ibang kumukuwenta na, hindi na sumasabay (ang naitabi ang gamit).
     * Kapag bumagsak ang kuwenta, walang ginagalaw sa cache (ang luma ang nananatili).
     */
    private function warmInput(string $key, callable $compute): array
    {
        $lock     = Cache::lock($key . ':lock', 120);
        $deadline = microtime(true) + max(0, (int) config('services.nexus.cold_wait', 15));
        while (!$lock->get()) {
            usleep(100000);
            if (microtime(true) >= $deadline) {
                $this->warming['busy'][] = $key;
                $hit = Cache::get($key);
                return is_array($hit) ? $hit : $compute();
            }
        }
        try {
            $value = $compute();
            Cache::put($key, $value, self::INPUTS_TTL);
            $this->warming['keys'][] = $key;

            return $value;
        } finally {
            $lock->release();
        }
    }

    /**
     * Pinapainit ang stock inputs ng default na /item/stock (walang start_date / end_date: mula sa unang araw ng nakaraang
     * buwan hanggang ngayon). Ang host ay Company::host() (APP_URL ng default na company), gaya ng page:
     * item_stock:stockin:v2:{host}:{huling sync}:{ngayon} at item_stock:moves:v2:{host}:{hangganan}:{source}:{huling sync}:{ngayon}.
     * Ang mga input ay hindi nakadepende sa mga petsa ng page, kaya iisa ang key ng lahat ng page call sa host na iyon.
     *
     * @return array{ok: bool, keys: array<int,string>, busy: array<int,string>, ms: int, error: ?string}
     */
    public function warmInputs(int $refreshClosedDays = 0): array
    {
        $t = microtime(true);
        $this->refreshClosed = max(0, $refreshClosedDays);
        $this->warming = ['keys' => [], 'busy' => []];
        $this->hostOverride = \App\Support\Company::host(); // spec 368: the company's address (the server's own for the default)
        try {
            $this->build(Carbon::now('Asia/Manila')->startOfMonth()->subMonth()->toDateString(), Carbon::now('Asia/Manila')->toDateString(), false);

            return ['ok' => true, 'keys' => $this->warming['keys'], 'busy' => $this->warming['busy'],
                    'ms' => (int) round((microtime(true) - $t) * 1000), 'error' => null];
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'keys' => $this->warming['keys'], 'busy' => $this->warming['busy'],
                    'ms' => (int) round((microtime(true) - $t) * 1000), 'error' => class_basename($e)];
        } finally {
            $this->warming = null;
            $this->hostOverride = null;
            $this->refreshClosed = 0;
        }
    }

    /**
     * Nexus stock-in kada pangalan: ang unang araw na may pieces at ang kabuuang pieces (hanggang ngayon), at ang
     * pinakabagong "remaining" kada pangalan (boxes na hindi pa nailalabas; display lang).
     *
     * @return array{stock_in: array<int,array{0:string,1:?string,2:int}>, remaining: array<int,array{0:string,1:int,2:string}>}
     */
    private function stockInRows(string $today): array
    {
        $stockIn = [];
        $remain  = [];
        if (!Schema::hasTable(StockInSync::TABLE)) return ['stock_in' => [], 'remaining' => []];

        foreach (\App\Support\Company::table(StockInSync::TABLE)
            ->where('stock_date', '<=', $today)
            ->selectRaw('item_name, MIN(CASE WHEN stock_in_pieces > 0 THEN stock_date END) as first_day, SUM(stock_in_pieces) as pieces')
            ->groupBy('item_name')->get() as $r) {
            $stockIn[] = [(string) $r->item_name, $r->first_day === null ? null : substr((string) $r->first_day, 0, 10), (int) $r->pieces];
        }
        $seen = [];
        foreach (\App\Support\Company::table(StockInSync::TABLE . ' as n')
            ->whereNotNull('n.as_of')->whereNotNull('n.remaining')
            ->whereNotExists(fn ($q) => $q->from(StockInSync::TABLE . ' as m')->tap(fn ($s) => \App\Support\Company::scopeHost($s, 'm.host_scope'))
                ->whereColumn('m.name_key', 'n.name_key')->whereColumn('m.as_of', '>', 'n.as_of'))
            ->orderByDesc('n.stock_date')
            ->get(['n.name_key', 'n.item_name', 'n.remaining', 'n.as_of']) as $r) {
            if (isset($seen[$r->name_key])) continue;
            $seen[$r->name_key] = true;
            $remain[] = [(string) $r->item_name, (int) $r->remaining, substr((string) $r->as_of, 0, 19)];
        }

        return ['stock_in' => $stockIn, 'remaining' => $remain];
    }

    /**
     * Shipped at returned kada araw, mula $lower (ang pinakamaagang simula ng tumutugmang item) hanggang ngayon.
     *
     * - Saradong araw (bago ang kahapon, Manila): kada araw sa cache nang 26 oras (item_stock:day:v1:{host}:shipped:{araw}
     *   at …:returned:{source}:{araw}); ang kulang lang ang kinukuwenta, isang range query para sa lahat ng kulang.
     *   Tinatanggap na kalumaan: ang pagbabago sa isang saradong araw (hal. lumang waybill na naging Returned o lumipat
     *   ang status, o nahuling J&T upload) ay lumalabas sa loob ng isang araw — sa 26 na oras, o mas maaga para sa huling
     *   7 saradong araw na ina-refresh gabi-gabi kasama ng 02:40 na daily pass.
     * - Kahapon at ngayon: live (item_stock:live:v3:…, 15 min, may bagong key bawat sync), kasama ang flags.
     *
     * @return array{shipped: array<int,array{0:string,1:string,2:int}>, returned: array, flags: array}
     */
    private function moves(ReturnedSource $source, string $lower, Carbon $now, string $host, string $syncKey): array
    {
        $today     = $now->toDateString();
        $liveFrom  = max($lower, $now->copy()->subDay()->toDateString());
        $closedTo  = $now->copy()->subDays(2)->toDateString();
        $until     = $now->format('Y-m-d H:i:s');

        $closed = $lower <= $closedTo ? $this->closedDays($source, $lower, $closedTo, $host) : ['shipped' => [], 'returned' => [], 'available' => true, 'likha_keys' => true];
        $live   = $this->cachedInputs(
            "item_stock:live:v3:$host:$liveFrom:" . $source->key() . ":$syncKey:$today",
            fn () => [
                'shipped'  => $this->shippedRows($liveFrom, $today),
                'returned' => $source->returned($liveFrom, $until)->toArray(),
            ]
        );
        $flags = $this->returnedFlags($source, $host, $now);

        $liveRet = ReturnedResult::fromArray($live['returned']);
        $byDay   = [];
        $pieces  = $liveRet->byDay ? [] : $liveRet->pieces;   // walang araw ang source: lahat ng pieces ay bilang
        foreach ($liveRet->byDay as $name => $perDay) {
            foreach ($perDay as $day => $n) {
                if ($day < $liveFrom) continue;                  // ang mga naunang araw ay galing sa saradong cache
                $byDay[$name][$day] = (int) $n;
                $pieces[$name] = ($pieces[$name] ?? 0) + (int) $n;
            }
        }
        foreach ($closed['returned'] as $day => $names) {
            foreach ($names as $name => $n) {
                $byDay[$name][$day] = ($byDay[$name][$day] ?? 0) + (int) $n;
                $pieces[$name] = ($pieces[$name] ?? 0) + (int) $n;
            }
        }
        $available = $liveRet->available && $closed['available'];
        $returned  = $available
            ? new ReturnedResult(true, $pieces, $liveRet->likhaKeys, [], null, $byDay)
            : ReturnedResult::unavailable($liveRet->note ?? 'not available');

        $shipped = $live['shipped'];
        foreach ($closed['shipped'] as $day => $rows) {
            foreach ($rows as [$name, $cnt]) $shipped[] = [$name, $day, $cnt];
        }

        return ['shipped' => $shipped, 'returned' => $returned->toArray(), 'flags' => $flags];
    }

    /**
     * Ang flags ng returned (walang signingtime / signingtime sa hinaharap; para sa lahat ng item): diagnostic lang, kaya
     * naka-cache nang 1 oras sa sariling key. Ang warm ay kinukuwenta ulit lang kapag 45 minuto na ang edad nito, kaya
     * ang page ay halos hindi nagbabayad nito, at ang warm kada 10 minuto ay hindi rin.
     */
    private function returnedFlags(ReturnedSource $source, string $host, Carbon $now): array
    {
        if (!method_exists($source, 'flags')) return [];
        $key = "item_stock:flags:v1:$host:" . $source->key() . ':' . $now->toDateString();
        $hit = Cache::get($key);
        $old = !is_array($hit) || ($this->warming !== null && (int) ($hit['at'] ?? 0) < $now->getTimestamp() - 2700);
        if (!$old) return (array) $hit['flags'];

        $flags = $source->flags($now->format('Y-m-d H:i:s'));
        Cache::put($key, ['at' => $now->getTimestamp(), 'flags' => $flags], 3600);

        return $flags;
    }

    /** Ilang segundo ang cache ng isang saradong araw (26 oras). */
    private const CLOSED_DAY_TTL = 93600;

    /**
     * Ang mga saradong araw [$from, $to]: galing sa cache kada araw; ang kulang (o, habang nagpapainit na may
     * refreshClosed, ang huling N araw) ay kinukuwenta sa isang range query bawat uri at itinatabi kada araw.
     *
     * @return array{shipped: array<string,array>, returned: array<string,array<string,int>>, available: bool, likha_keys: bool}
     */
    private function closedDays(ReturnedSource $source, string $from, string $to, string $host): array
    {
        $days = array_map(fn ($d) => $d->toDateString(), iterator_to_array(\Carbon\CarbonPeriod::create($from, $to)));
        $sKey = fn (string $d) => "item_stock:day:v1:$host:shipped:$d";
        $rKey = fn (string $d) => "item_stock:day:v1:$host:returned:" . $source->key() . ":$d";
        $force = $this->warming !== null && $this->refreshClosed > 0
            ? array_slice($days, -$this->refreshClosed) : [];

        $read = function () use ($days, $sKey, $rKey, $force) {
            $hits = Cache::many(array_merge(array_map($sKey, $days), array_map($rKey, $days)));
            $missS = $missR = [];
            foreach ($days as $d) {
                if (!is_array($hits[$sKey($d)] ?? null) || in_array($d, $force, true)) $missS[] = $d;
                if (!is_array($hits[$rKey($d)] ?? null) || in_array($d, $force, true)) $missR[] = $d;
            }

            return [$hits, $missS, $missR];
        };

        $unavailable = false;
        [$hits, $missS, $missR] = $read();
        if ($missS || $missR) {
            // Isang kuwenta lang ng kulang na araw kahit sabay-sabay: ang iba ay naghihintay at binabasa ulit ang cache.
            $lock     = Cache::lock("item_stock:day:v1:$host:" . $source->key() . ':lock', 300);
            $deadline = microtime(true) + max(0, (int) config('services.nexus.cold_wait', 15));
            $got      = $lock->get();
            while (!$got && microtime(true) < $deadline) {
                usleep(100000);
                [$hits, $missS, $missR] = $read();
                if (!$missS && !$missR) break;
                $got = $lock->get();
            }
            try {
                if ($got) [$hits, $missS, $missR] = $read();
                $put = [];
                if ($missS) {
                    $byDay = array_fill_keys($missS, []);
                    foreach ($this->shippedRows(min($missS), max($missS)) as [$name, $day, $cnt]) {
                        if (isset($byDay[$day])) $byDay[$day][] = [$name, $cnt];
                    }
                    foreach ($byDay as $d => $rows) { $put[$sKey($d)] = $rows; $hits[$sKey($d)] = $rows; }
                }
                if ($missR) {
                    $res = $source instanceof JntReturnedSource
                        ? $source->returnedClosed(min($missR), max($missR) . ' 23:59:59')
                        : $source->returned(min($missR), max($missR) . ' 23:59:59');
                    if (!$res->available) {
                        $unavailable = true;                     // hindi itinatabi; ang shipped ay tuloy pa rin
                    } else {
                        $byDay = array_fill_keys($missR, []);
                        foreach ($res->byDay ?: [] as $name => $perDay) {
                            foreach ($perDay as $d => $n) if (isset($byDay[$d])) $byDay[$d][$name] = (int) $n;
                        }
                        foreach ($byDay as $d => $names) { $put[$rKey($d)] = $names; $hits[$rKey($d)] = $names; }
                    }
                }
                if ($put) Cache::putMany($put, self::CLOSED_DAY_TTL);
            } finally {
                if ($got) $lock->release();
            }
        }

        $out = ['shipped' => [], 'returned' => [], 'available' => !$unavailable, 'likha_keys' => true];
        foreach ($days as $d) {
            $out['shipped'][$d]  = $hits[$sKey($d)] ?? [];
            $out['returned'][$d] = $hits[$rKey($d)] ?? [];
        }

        return $out;
    }

    /**
     * Shipped kada item at araw (Manila) ng UNANG J&T submission ng waybill, mula $from hanggang $to (kasama). Ang
     * waybill na unang na-submit bago ang $from ay hindi kasama (bago ang simula ng lahat ng item, o nasa saradong araw).
     * @return array<int,array{0:string,1:string,2:int}>
     */
    private function shippedRows(string $from, string $to): array
    {
        return array_map(
            fn ($r) => [(string) ($r->item_name ?? ''), substr((string) $r->day, 0, 10), (int) $r->cnt],
            DB::select(self::shippedSql(), self::shippedBindings($from, $to))
        );
    }

    /**
     * Ang SQL ng shipped kada item at araw (para rin sa EXPLAIN); bindings: shippedBindings().
     * Ang unang J&T row ng waybill = ang row na walang mas naunang row ng parehong waybill (mas maagang submission_time,
     * o parehong oras at mas mababang id). Kapag ito ay ≥ $lower, wala ring row bago ang $lower. Isang subquery sa index ng
     * waybill kada row (walang GROUP BY sa buong from_jnts), at ang range ng submission_time ay dumadaan sa index nito.
     */
    public static function shippedSql(): string
    {
        $item = self::col('ITEM_NAME');

        return "SELECT $item AS item_name, DATE(f.submission_time) AS day, COUNT(*) AS cnt
             FROM macro_output mo
             JOIN (SELECT fj.waybill_number, fj.submission_time FROM from_jnts fj
                   WHERE fj.submission_time >= ? AND fj.submission_time <= ?
                     AND NOT EXISTS (SELECT 1 FROM from_jnts b
                                     WHERE b.waybill_number = fj.waybill_number
                                       AND (b.submission_time < fj.submission_time
                                            OR (b.submission_time = fj.submission_time AND b.id < fj.id)))) f
               ON f.waybill_number = mo.waybill
             WHERE " . self::rowSql(\App\Support\Company::current()) . "
             GROUP BY $item, DATE(f.submission_time)"; // spec 368b: the company's pages only (bindings: shippedBindings)
    }

    /** @return array<int,mixed> */
    public static function shippedBindings(string $from, ?string $to = null): array
    {
        return array_merge([$from . ' 00:00:00', ($to ?? '9999-12-31') . ' 23:59:59'], self::rowBindings());
    }

    /**
     * Isang result set (normal o lugi) ng isang base item.
     * $vel = ['units','days'] ng velocity na gagamitin (14-day o 7-day); $palugit = araw ng palugit.
     * Phasing Out / Dormant = HOLD lang (walang lead, walang palugit). stock_ready = false → walang
     * order_qty/doi/order_by/colour, pero ang doi_note (galing sa lifecycle at velocity lang) ay nananatili.
     *
     * @param array<string,mixed> $c
     * @param array{units:int,days:int} $vel
     * @return array<string,mixed>
     */
    private function restockSet(array $c, array $vel, int $palugit): array
    {
        $holdOnly = in_array($c['lifecycle'], ['phasing_out', 'dormant'], true);
        $v        = $vel['units'] > 0 ? $vel['units'] / $vel['days'] : 0.0;
        $set = [
            'units_per_day' => round($holdOnly ? $c['upd14'] : $v, 2),
            // araw sa likod ng units_per_day (7 kapag 7-day ang nanalo sa Scaling; HOLD-only = 14-day window)
            'velocity_days' => $holdOnly ? $c['upd14_days'] : $vel['days'],
            'palugit'       => $holdOnly ? null : $palugit,
            'doi'           => null,
            'doi_note'      => $holdOnly ? 'walang_benta' : ($v > 0 && $v < self::NEAR_ZERO ? 'halos_walang_benta' : null),
            'order_qty'     => null, 'order_by' => null, 'colour' => null,
        ];
        if (!$c['ready']) return $set;

        $lead  = $c['lead'];
        $stock = $c['stock'];
        if ($holdOnly) {
            $set['order_qty'] = (int) max(0, ceil($c['hold'] - $c['inc'] - $stock));
            $set['colour']    = 'grey';
            return $set;
        }

        $set['order_qty'] = (int) max(0, ceil(round($c['hold'] + $v * ($lead + $palugit) - $c['inc'] - $stock, 6)));
        if ($v > 0) {
            // Walang paghahati sa umuulit na float; ang naka-round na doi ang nagpapasya ng kulay at petsa.
            $doi = round(($stock + $c['inc'] - $c['hold']) * $vel['days'] / $vel['units'], 1);
            $set['doi']      = $doi;
            $set['order_by'] = $doi < $lead ? 'now' : $c['endDay']->copy()->addDays((int) floor($doi - $lead))->toDateString();
            $set['colour']   = $set['doi_note'] !== null ? 'grey' : ($doi < $lead ? 'red' : ($doi < $lead + $palugit ? 'amber' : 'green'));
        }
        return $set;
    }

    /**
     * Lifecycle ng base item as-of $end — parehong kahulugan ng /jnt/supply (bilang ang LAHAT ng macro_output
     * rows). Kapag walang first date sa (naka-cache na) mapa pero may order sa window, window_first ang gamit.
     * @return array{0:string,1:bool} [lifecycle, auto]
     */
    private function lifecycleOf(string $k, array $life, array $firstDate, string $end, ?string $override): array
    {
        if ($override !== null && $override !== '') return [$override, false];

        $first = $firstDate[$k] ?? ($life[$k]['window_first'] ?? null);
        $days  = $first
            ? (int) Carbon::parse($first, 'Asia/Manila')->diffInDays(Carbon::parse($end, 'Asia/Manila'))
            : 9999;
        $recent = round(($life[$k]['recent'] ?? 0) / self::DEMAND_DAYS, 4);
        $prev   = round(($life[$k]['prev'] ?? 0) / self::DEMAND_DAYS, 4);

        return [ItemLifecycle::classify(
            $recent, $prev, $days, $first !== null,
            ItemLifecycle::NEW_ITEM_DAYS, ItemLifecycle::LONG_RUNNING_DAYS,
            ItemLifecycle::SCALE_THRESHOLD, ItemLifecycle::DECLINE_THRESHOLD
        ), true];
    }

    /** base key => ['recent','prev','window_first'] — recent = end−13..end, prev = end−27..end−14 (units). */
    private function lifecycleInputs(string $end): array
    {
        $endC  = Carbon::parse($end, 'Asia/Manila');
        $item  = $this->col('ITEM_NAME');
        // Spec 404: OrderPages::rollup's parts, grouped and added up (as demandByBase).
        $rows  = \App\Services\OrderEncode\OrderPages::rollup(DB::table('macro_output as mo'), 'mo.PAGE', // spec 368b: the company's orders
            fn ($q) => $q
                ->whereBetween('mo.ts_date', [$endC->copy()->subDays(2 * self::DEMAND_DAYS - 1)->toDateString(), $end])
                ->selectRaw(
                    "$item as item_name,
                     SUM(CASE WHEN mo.ts_date >= ? THEN 1 ELSE 0 END) as recent,
                     SUM(CASE WHEN mo.ts_date <= ? THEN 1 ELSE 0 END) as prev,
                     MIN(mo.ts_date) as window_first",
                    [$endC->copy()->subDays(self::DEMAND_DAYS - 1)->toDateString(), $endC->copy()->subDays(self::DEMAND_DAYS)->toDateString()]
                )
                ->groupByRaw($item),
            fn ($o) => $o->select('item_name')
                ->selectRaw('SUM(recent) as recent, SUM(prev) as prev, MIN(window_first) as window_first')
                ->groupBy('item_name'))
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $p = ItemBaseKey::parse(trim((string) ($r->item_name ?? '')));
            if ($p['key'] === '') continue;
            $first = substr((string) $r->window_first, 0, 10);
            $d = $out[$p['key']] ??= ['recent' => 0, 'prev' => 0, 'window_first' => $first];
            $d['recent'] += (int) $r->recent * $p['qty'];
            $d['prev']   += (int) $r->prev * $p['qty'];
            if ($first < $d['window_first']) $d['window_first'] = $first;
            $out[$p['key']] = $d;
        }
        return $out;
    }

    /** base key => pinakamaagang order date <= $end. Buong scan ng macro_output kaya naka-cache (12 oras). */
    private function firstDates(string $end): array
    {
        $key = 'item_stock:first_dates:v1:' . \App\Support\Company::host() . ':' . $end;

        return Cache::remember($key, self::FIRST_DATES_TTL, function () use ($end) {
            $item = $this->col('ITEM_NAME');
            // Spec 404: OrderPages::rollup's parts, the least first date of the two.
            $rows = \App\Services\OrderEncode\OrderPages::rollup(DB::table('macro_output as mo'), 'mo.PAGE', // spec 368b: the company's orders
                fn ($q) => $q->where('mo.ts_date', '<=', $end)
                    ->selectRaw("$item as item_name, MIN(mo.ts_date) as first_date")
                    ->groupByRaw($item),
                fn ($o) => $o->select('item_name')->selectRaw('MIN(first_date) as first_date')->groupBy('item_name'))
                ->get();

            $out = [];
            foreach ($rows as $r) {
                $k = ItemBaseKey::key(trim((string) ($r->item_name ?? '')));
                if ($k === '' || $r->first_date === null) continue;
                $d = substr((string) $r->first_date, 0, 10);
                if (!isset($out[$k]) || $d < $out[$k]) $out[$k] = $d;
            }
            return $out;
        });
    }

    /** lifecycle => araw ng palugit galing supply_settings (palugit_*); wala = default sa code. */
    private function palugitDefaults(): array
    {
        $out = self::PALUGIT_DEFAULTS;
        if (!Schema::hasTable('supply_settings')) return $out;

        $keys = array_map(fn ($n) => 'palugit_' . $n, array_keys($out));
        foreach (\App\Support\Company::table('supply_settings')->whereIn('key', $keys)->pluck('value', 'key') as $key => $value) {
            if (is_numeric($value)) $out[substr($key, 8)] = (int) $value;
        }
        return $out;
    }

    /** Column ng macro_output (alias mo), naka-quote ayon sa driver. */
    public static function col(string $name): string
    {
        return DB::getDriverName() === 'pgsql' ? 'mo."' . $name . '"' : 'mo.`' . $name . '`';
    }

    /**
     * Spec 368b: the company filter of a raw query on macro_output (alias mo): [' AND …', bindings]. The server's own
     * company leaves out the pages of another company (none today: ['', []], the SQL stays as before); another company
     * keeps its own pages only.
     * Spec 368g (G2): with more than one company the orders of the company by order id (OrderPages::whereSql: the
     * order's macro_output_pages row; no row = the server's company), not by page name. One company: as before.
     *
     * @return array{0: string, 1: array<int, string>}
     */
    public static function pageSql(?string $co = null): array
    {
        $co ??= \App\Support\Company::current();
        if (!\App\Support\Company::single()) {
            [$sql, $bindings] = \App\Services\OrderEncode\OrderPages::whereSql('mo', 'PAGE', $co);

            return [$sql === '' ? '' : ' AND ' . $sql, $bindings];
        }
        $page = self::col('PAGE');
        $own  = $co !== \App\Support\Company::default();
        $list = $own ? \App\Support\Company::pages($co) : \App\Support\Company::foreignPages($co);
        if ($list === []) return [$own ? ' AND 1 = 0' : '', []];

        return [" AND $page " . ($own ? 'IN' : 'NOT IN') . ' (' . implode(',', array_fill(0, count($list), '?')) . ')', $list];
    }

    /** notCancelledSql() and the company's pages (pageSql()); bindings: rowBindings(). One company: notCancelledSql(). */
    public static function rowSql(?string $co = null): string
    {
        return self::notCancelledSql() . self::pageSql($co)[0];
    }

    /** @return array<int, string> the bindings of rowSql() */
    public static function rowBindings(?string $co = null): array
    {
        return array_merge(HoldService::CANCELLED_STATUSES, self::pageSql($co)[1]);
    }

    /** STATUS expression kapareho ng HoldService::liveHoldQuery (bindings: HoldService::CANCELLED_STATUSES). */
    public static function notCancelledSql(): string
    {
        $status = self::col('STATUS');
        $marks  = implode(',', array_fill(0, count(HoldService::CANCELLED_STATUSES), '?'));
        return "($status IS NULL OR LOWER(REPLACE(REPLACE(TRIM($status), ' ', ''), '_', '')) NOT IN ($marks))";
    }

    /** base key => ['name','units','variants'=>[raw=>units]] — kapareho ng /item/worklist HOLD. */
    private function holdByBase(string $start, string $end): array
    {
        $svc  = app(HoldService::class);
        $rows = $svc->liveHoldByItem($start, $end); // spec 404: the company's orders as parts, counted and added up

        $out = [];
        foreach ($svc->groupUnitsByBaseItem($rows) as $info) {
            $k = ItemBaseKey::key($info['name']);
            $out[$k] ??= ['name' => $info['name'], 'units' => 0, 'variants' => []];
            $out[$k]['units'] += (int) $info['units'];
            foreach ($info['variants'] as $n => $u) $out[$k]['variants'][$n] = true;
        }
        return $out;
    }

    /** base key => ['name','units','first','variants'=>[raw=>true]] — huling 14 araw hanggang $end. */
    private function demandByBase(string $end): array
    {
        $from  = Carbon::parse($end, 'Asia/Manila')->subDays(self::DEMAND_DAYS - 1)->toDateString();
        $from7 = Carbon::parse($end, 'Asia/Manila')->subDays(self::SCALING_DAYS - 1)->toDateString();
        $item  = $this->col('ITEM_NAME');
        // Spec 404: the company's orders as OrderPages::rollup's parts, each grouped and added up (SUM of the counts, MIN
        // of the first dates), not scope()'s two subqueries per order.
        $rows = \App\Services\OrderEncode\OrderPages::rollup(DB::table('macro_output as mo'), 'mo.PAGE', // spec 368b: the company's orders
            fn ($q) => $q
                ->whereBetween('mo.ts_date', [$from, $end])
                ->whereRaw($this->notCancelledSql(), HoldService::CANCELLED_STATUSES)
                ->selectRaw(
                    "$item as item_name, COUNT(*) as cnt, MIN(mo.ts_date) as first_date,
                     SUM(CASE WHEN mo.ts_date >= ? THEN 1 ELSE 0 END) as cnt7",
                    [$from7]
                )
                ->groupByRaw($item),
            fn ($o) => $o->select('item_name')
                ->selectRaw('SUM(cnt) as cnt, MIN(first_date) as first_date, SUM(cnt7) as cnt7')
                ->groupBy('item_name'))
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $raw = trim((string) ($r->item_name ?? ''));
            if ($raw === '') continue;
            $p = ItemBaseKey::parse($raw);
            if ($p['key'] === '') continue;
            $first = substr((string) $r->first_date, 0, 10);
            $d = $out[$p['key']] ??= ['name' => $p['base'], 'units' => 0, 'units7' => 0, 'first' => $first, 'variants' => []];
            $d['units']  += (int) $r->cnt * $p['qty'];
            $d['units7'] += (int) $r->cnt7 * $p['qty'];
            if ($first < $d['first']) $d['first'] = $first;
            $d['variants'][$raw] = true;
            $out[$p['key']] = $d;
        }
        return $out;
    }

    /**
     * Units na umalis mula START: waybills na ang PINAKAUNANG J&T record ay >= START
     * (submission_time). Walang submission_time = hindi mabibilang.
     * @return array{units: array<string,int>, names: array<string,string>}
     */
    private function leftByBase(string $stockStart): array
    {
        return $this->leftFromRows($this->leftRows($stockStart));
    }

    /** Ang grouped query ng leftByBase: [[raw ITEM_NAME, bilang ng row], ...] (array lang, para ma-cache). */
    private function leftRows(string $stockStart): array
    {
        $from = $stockStart . ' 00:00:00';
        $item = $this->col('ITEM_NAME');
        $rows = DB::select(
            "SELECT $item AS item_name, COUNT(*) AS cnt
             FROM macro_output mo
             JOIN (SELECT DISTINCT fj.waybill_number FROM from_jnts fj
                   WHERE fj.submission_time >= ?
                     AND NOT EXISTS (SELECT 1 FROM from_jnts fj2
                                     WHERE fj2.waybill_number = fj.waybill_number
                                       AND fj2.submission_time < ?)) s
               ON s.waybill_number = mo.waybill
             WHERE " . self::rowSql($co = \App\Support\Company::current()) . "
             GROUP BY $item",
            array_merge([$from, $from], self::rowBindings($co)) // spec 368b: the company's pages only
        );

        return array_map(fn ($r) => [(string) ($r->item_name ?? ''), (int) $r->cnt], $rows);
    }

    /** @return array{units: array<string,int>, names: array<string,string>} */
    private function leftFromRows(array $rows): array
    {
        $units = [];
        $names = [];
        foreach ($rows as [$name, $cnt]) {
            $raw = trim($name);
            if ($raw === '') continue;
            $p = ItemBaseKey::parse($raw);
            if ($p['key'] === '') continue;
            $units[$p['key']] = ($units[$p['key']] ?? 0) + $cnt * $p['qty'];
            $names[$p['key']] ??= $p['base'];
        }
        return ['units' => $units, 'names' => $names];
    }

    /** base key => Σ received_qty ng POs na na-count mula START (discount line hindi kasama). */
    private function receivedByKey(string $stockStart): array
    {
        if (!Schema::hasTable('supply_order_items') || !Schema::hasTable('supply_orders')) return [];
        $rows = DB::table('supply_order_items as i')
            ->join('supply_orders as o', fn ($j) => \App\Support\Company::scopeHost($j->on('o.id', '=', 'i.supply_order_id'), 'o.host_scope'))
            ->tap(fn ($q) => \App\Support\LiveSupplyOrders::only($q))
            ->where('o.counted_at', '>=', $stockStart . ' 00:00:00')
            ->whereNotNull('i.received_qty')
            ->where('i.unit_cost', '>=', 0)
            ->selectRaw('i.item_key as item_key, SUM(i.received_qty) as qty')
            ->groupBy('i.item_key')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $k = ItemBaseKey::key((string) $r->item_key);
            if ($k !== '') $out[$k] = ($out[$k] ?? 0) + (int) $r->qty;
        }
        return $out;
    }

    /** base key => Σ max(0, ordered − received) sa open POs (ordered|delivered). */
    private function incomingByKey(): array
    {
        if (!Schema::hasTable('supply_order_items') || !Schema::hasTable('supply_orders')) return [];
        $marks = implode(',', array_fill(0, count(self::OPEN_PO_STATUSES), '?'));
        $rows = DB::table('supply_order_items as i')
            ->join('supply_orders as o', fn ($j) => \App\Support\Company::scopeHost($j->on('o.id', '=', 'i.supply_order_id'), 'o.host_scope'))
            ->tap(fn ($q) => \App\Support\LiveSupplyOrders::only($q))
            ->whereIn('o.status', self::OPEN_PO_STATUSES)
            ->where('i.ordered_qty', '>', 0)
            ->where('i.unit_cost', '>=', 0)
            ->selectRaw(
                'i.item_key as item_key, SUM(CASE WHEN i.ordered_qty > COALESCE(i.received_qty, 0)
                    THEN i.ordered_qty - COALESCE(i.received_qty, 0) ELSE 0 END) as qty'
            )
            ->groupBy('i.item_key')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $k = ItemBaseKey::key((string) $r->item_key);
            if ($k !== '' && (int) $r->qty > 0) $out[$k] = ($out[$k] ?? 0) + (int) $r->qty;
        }
        return $out;
    }

    /** base key => ['lead','palugit_override','lifecycle_override']; pinakamababang id ang nananalo kapag doble. */
    private function settingsByKey(): array
    {
        if (!Schema::hasTable('supply_item_settings')) return [];
        $cols = ['item_name', 'lead_time_days'];
        foreach (['lifecycle_override', 'palugit_override'] as $c) {
            if (Schema::hasColumn('supply_item_settings', $c)) $cols[] = $c;
        }
        $out = [];
        foreach (\App\Support\Company::table('supply_item_settings')->orderBy('id')->get($cols) as $s) {
            $k = ItemBaseKey::key((string) $s->item_name);
            if ($k === '' || isset($out[$k])) continue;
            $out[$k] = [
                'lead'               => $s->lead_time_days !== null ? (int) $s->lead_time_days : self::DEFAULT_LEAD,
                'palugit_override'   => ($s->palugit_override ?? null) !== null ? (int) $s->palugit_override : null,
                'lifecycle_override' => $s->lifecycle_override ?? null,
            ];
        }
        return $out;
    }

    private function categoryByKey(): array
    {
        if (!Schema::hasTable('item_category_assignments') || !Schema::hasTable('item_categories')) return [];
        $out = [];
        $rows = \App\Support\Company::table('item_category_assignments as a')
            ->join('item_categories as c', fn ($j) => \App\Support\Company::scopeHost($j->on('c.id', '=', 'a.category_id'), 'c.host_scope'))
            ->get(['a.item_key', 'c.id as category_id', 'c.name as category_name']);
        foreach ($rows as $r) $out[(string) $r->item_key] = ['id' => (int) $r->category_id, 'name' => $r->category_name];
        return $out;
    }

    private function categories(): array
    {
        if (!Schema::hasTable('item_categories')) return [];
        return \App\Support\Company::table('item_categories')->orderBy('sort_order')->orderBy('id')->get(['id', 'name'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name])->all();
    }

    private function stockStart(): ?string
    {
        return self::startSetting();
    }

    /** app_settings.item_stock_start kapag totoong petsa (Y-m-d); kung hindi, null (wala pang stock). */
    public static function startSetting(): ?string
    {
        if (!Schema::hasTable('app_settings')) return null;
        $v = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey(self::START_SETTING))->value('value');
        $v = is_string($v) ? trim($v) : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            return null;
        }
        return $v;
    }

    /**
     * lower(trim(raw ITEM_NAME)) => ['item_value', 'item_value_ceo'?] para sa mga raw name na may order sa range
     * at sa mga pangalan sa cogs (/cogs_ceo, CEO lang) na date <= $end.
     * Rule ng OwnerPrivateController (latest cogs row <= $end, by ItemAliasResolver::canonicalKey);
     * item_value_ceo (cogs_ceo, parehong rule, walang fallback) ay kasama LANG kung $withCeoValue.
     */
    private function values(string $start, string $end, bool $withCeoValue): array
    {
        $item  = $this->col('ITEM_NAME');
        // Spec 404: the distinct names of OrderPages::union's parts (UNION drops the same name twice, as DISTINCT).
        $names = \App\Services\OrderEncode\OrderPages::union(DB::table('macro_output as mo'), 'mo.PAGE', // spec 368b: the company's orders
            fn ($q) => $q->whereBetween('mo.ts_date', [$start, $end])
                ->whereRaw("NULLIF(TRIM($item), '') IS NOT NULL")
                ->distinct()
                ->selectRaw("$item as item_name"))
            ->pluck('item_name');

        // Isama rin ang mga pangalan sa cogs (page-only na item, walang order sa range) — parehong rows na binabasa.
        $aliases  = new ItemAliasResolver();
        $cogsSeen = [];
        $ceoSeen  = [];
        $cogs     = $this->latestCost('cogs', $end, $aliases, false, $cogsSeen);
        $ceo      = $withCeoValue ? $this->latestCost('cogs_ceo', $end, $aliases, true, $ceoSeen) : [];

        $out = [];
        foreach (array_merge($names->all(), $cogsSeen, $ceoSeen) as $raw) {
            $raw = (string) $raw;
            $key = mb_strtolower(trim($raw));
            if ($key === '') continue;
            $ck  = $aliases->canonicalKey($raw);
            $out[$key] = ['item_value' => $cogs[$ck] ?? null];
            if ($withCeoValue) $out[$key]['item_value_ceo'] = $ceo[$ck] ?? null;
        }
        return $out;
    }

    /** canonical key => unit_cost ng pinakabagong row na date <= $end (first-seen sa date DESC). */
    private function latestCost(string $table, string $end, ItemAliasResolver $aliases, bool $keepNull, array &$rawNames): array
    {
        if (!Schema::hasTable($table)) return [];
        $map = [];
        foreach (\App\Support\Company::table($table)->where('date', '<=', $end)->orderByDesc('date')->get(['item_name', 'unit_cost']) as $r) {
            $rawNames[mb_strtolower(trim((string) ($r->item_name ?? '')))] ??= (string) $r->item_name;
            $k = $aliases->canonicalKey((string) ($r->item_name ?? ''));
            if ($k === '' || array_key_exists($k, $map)) continue;
            $map[$k] = $r->unit_cost !== null ? (float) $r->unit_cost : ($keepNull ? null : 0.0);
        }
        return $map;
    }
}
