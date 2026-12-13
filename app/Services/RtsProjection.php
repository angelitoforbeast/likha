<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Projected RTS% ng bawat page+item, kasama ang mga order na nasa biyahe pa.
 *
 * Projected = (Returned + For Return + Σ in-transit × p(edad, item)) ÷ (mga order na may J&T state).
 * Ang p(edad) = tsansang magtatapos na Returned ang order na In Transit/Delivering pa sa edad na iyon (araw mula
 * submission_time). Natututunan ito ng `rts:learn` gabi-gabi mula sa status_logs ng mga order na tapos na
 * (huling 8 linggo) at naka-save sa app_settings; item rate lang kapag may sapat na sample, kung hindi pooled.
 */
class RtsProjection
{
    public const KEY = 'rts_projection_rates';
    public const MAX_AGE = 14;            // edad (araw) na may sariling p; mas matanda = p ng 14
    public const MIN_ITEM_SAMPLES = 30;   // sample ng isang item sa isang edad bago gamitin ang sariling p
    public const LEARN_WEEKS = 8;
    public const MIN_MATCHED_FLAG = 30;   // kulang sa order = walang ratio (kaya walang kulay ng CF) at wala sa feed
    private const TZ = 'Asia/Manila';
    private const MAX_JSON = 60000;       // app_settings.value ay TEXT (64 KB sa MySQL)

    /** D delivered, R returned, F for return, T in transit / delivering / iba pa; null = walang status. */
    public static function statusClass(?string $status): ?string
    {
        $s = preg_replace('/\s+/u', ' ', trim(mb_strtolower((string) $status)));
        if ($s === '') return null;
        if (str_contains($s, 'returned')) return 'R';
        if (str_contains($s, 'for return') || preg_match('/\brts\b/', $s)) return 'F';
        if (str_contains($s, 'delivered')) return 'D';

        return 'T';
    }

    public static function itemKey(string $page, string $item, ItemAliasResolver $aliases): string
    {
        return strtolower(trim($page)) . '||' . $aliases->canonicalKey($item);
    }

    /** @return array{learned_at?:string,pooled:array,items:array} */
    public function rates(): array
    {
        if (!Schema::hasTable('app_settings')) return ['pooled' => [], 'items' => []];
        $j = json_decode((string) AppSetting::get(self::KEY, ''), true);

        return is_array($j) ? $j + ['pooled' => [], 'items' => []] : ['pooled' => [], 'items' => []];
    }

    /** Kinukuwenta ulit ang rate table at sine-save. Mga order na tapos (Delivered/Returned/For Return) lang, may status_logs. */
    public function learn(): array
    {
        $table = $this->learnTable(Carbon::now(self::TZ));

        // Kasya sa TEXT: ibaba muna ang mga item na pinakakaunti ang sample.
        while (strlen(json_encode($table)) > self::MAX_JSON && $table['items']) {
            $least = array_keys($table['items']);
            usort($least, fn ($a, $b) => array_sum(array_column($table['items'][$a], 'n')) <=> array_sum(array_column($table['items'][$b], 'n')));
            unset($table['items'][$least[0]]);
        }
        AppSetting::set(self::KEY, json_encode($table));

        return $table;
    }

    /**
     * Ang rate table na alam sa oras na $now (hindi sine-save). $asOf = true: ang kinalabasan ng order ay ang state nito sa
     * status logs noong $now (hindi ang kasalukuyang status), at mga order na nai-submit hanggang $now lang, para walang
     * silip sa hinaharap kapag nakaraang araw ang $now.
     */
    public function learnTable(Carbon $now, bool $asOf = false): array
    {
        $since = $now->copy()->subWeeks(self::LEARN_WEEKS)->toDateTimeString();
        $at = $now->toDateTimeString();
        $aliases = new ItemAliasResolver();
        $pooled = [];
        $items = [];
        $seen = [];

        // Spec 368b: learned from the company's own orders (its rates are its own setting).
        \App\Services\OrderEncode\OrderPages::scope(DB::table('from_jnts as j'), 'mo.PAGE')
            ->join('macro_output as mo', 'mo.waybill', '=', 'j.waybill_number')
            ->where('j.submission_time', '>=', $since)
            ->when($asOf, fn ($q) => $q->where('j.submission_time', '<=', $at))
            ->whereNotNull('j.status_logs')
            ->select('j.id', 'j.status', 'j.submission_time', 'j.status_logs', 'mo.PAGE', 'mo.ITEM_NAME')
            ->chunkById(1000, function ($chunk) use (&$pooled, &$items, &$seen, $now, $at, $asOf, $aliases) {
                foreach ($chunk as $o) {
                    if (isset($seen[$o->id])) continue;
                    $seen[$o->id] = true;

                    $logs = $asOf ? $this->logs($o->status_logs) : null;
                    $outcome = $asOf ? ($logs ? $this->stateAt($logs, $at) : null) : self::statusClass($o->status);
                    if (!in_array($outcome, ['D', 'R', 'F'], true)) continue;
                    $logs ??= $this->logs($o->status_logs);
                    if (!$logs) continue;   // walang history = hindi alam ang state sa bawat edad

                    $sub = Carbon::parse($o->submission_time, self::TZ);
                    $key = self::itemKey((string) $o->PAGE, (string) $o->ITEM_NAME, $aliases);
                    for ($age = 0; $age <= self::MAX_AGE; $age++) {
                        $cut = $sub->copy()->addDays($age);
                        if ($cut->gt($now)) break;
                        if ($this->stateAt($logs, $cut->toDateTimeString()) !== 'T') continue;
                        $rts = $outcome === 'D' ? 0 : 1;
                        $pooled[$age][0] = ($pooled[$age][0] ?? 0) + 1;
                        $pooled[$age][1] = ($pooled[$age][1] ?? 0) + $rts;
                        $items[$key][$age][0] = ($items[$key][$age][0] ?? 0) + 1;
                        $items[$key][$age][1] = ($items[$key][$age][1] ?? 0) + $rts;
                    }
                }
            }, 'j.id', 'id');

        $cell = fn ($c) => ['p' => round($c[1] / $c[0], 4), 'n' => $c[0]];
        $outItems = [];
        foreach ($items as $key => $byAge) {
            foreach ($byAge as $age => $c) {
                if ($c[0] >= self::MIN_ITEM_SAMPLES) $outItems[$key][$age] = $cell($c);
            }
        }
        return ['learned_at' => $now->toDateTimeString(), 'pooled' => array_map($cell, $pooled), 'items' => $outItems];
    }

    /**
     * Isang row bawat page+item ng mga order na ts_date nasa $from..$to. Key: "page||canonical item".
     * $asOf: ang projection na alam lang sa oras na iyon: mga order hanggang sa araw na iyon, ang state ng bawat isa ay ang
     * huling status log hanggang doon (wala pang J&T state kung hindi pa nai-submit), ang edad ay hanggang doon, at ang
     * p(edad) ay natutunan mula sa alam noon (learnTable). Walang $asOf = ngayon, kasalukuyang status at naka-save na rate.
     *
     * $price: null = lahat ng presyo; 'latest' = ang mga order lang sa pinakabagong presyo ng page+item (latestPrice(),
     * hanggang $to); 'latest_complete' (spec 376, /owner/rts-check) = gaya ng 'latest' pero ang presyo ay mula sa
     * pinakabagong BUONG araw: hindi binibilang ang araw ng $now (bahagya pa), maliban kung iyon lang ang araw ng key;
     * [itemKey => presyo] = ang presyong iyon lang para sa mga key na nakalista, lahat para sa iba. Kapag
     * sinala, kasama ang mga order na buong multiple ng presyo (2×, 3× = ilang piraso), at may "price" (buong piso, o
     * null) ang row.
     */
    public function rows(string $from, string $to, ?Carbon $asOf = null, string|array|null $price = null): array
    {
        $now = $asOf ? $asOf->copy()->setTimezone(self::TZ) : Carbon::now(self::TZ);
        $rates = $asOf ? $this->learnTable($now, true) : $this->rates();
        if ($asOf && $to > $now->toDateString()) $to = $now->toDateString();
        $aliases = new ItemAliasResolver();
        $buckets = [];   // itemKey => [presyo => bilang]
        $labels = [];
        $daily = [];     // itemKey => [ts_date => [presyo => bilang]] ng mga order na may presyo
        $lastAt = [];    // itemKey => [presyo => [ts_date, id]] ng pinakabagong order sa presyong iyon
        $seen = [];

        $q = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output as mo'), 'mo.PAGE') // spec 368b: the company's pages
            ->leftJoin('from_jnts as j', 'j.waybill_number', '=', 'mo.waybill')
            ->whereBetween('mo.ts_date', [$from, $to])
            ->whereNotNull('mo.waybill')->where('mo.waybill', '!=', '')
            ->select(array_merge(['mo.id', 'mo.ts_date', 'mo.COD', 'mo.waybill', 'mo.PAGE', 'mo.ITEM_NAME', 'j.status', 'j.submission_time'], $asOf ? ['j.status_logs'] : []));

        foreach ($q->cursor() as $o) {
            if (isset($seen[$o->waybill])) continue;
            $seen[$o->waybill] = true;

            $key = self::itemKey((string) $o->PAGE, (string) $o->ITEM_NAME, $aliases);
            $labels[$key] ??= ['page' => trim((string) $o->PAGE), 'item' => trim((string) $o->ITEM_NAME)];
            $cod = self::price($o->COD);
            if ($cod > 0) {
                $at = [substr((string) $o->ts_date, 0, 10), (int) $o->id];
                $daily[$key][$at[0]][$cod] = ($daily[$key][$at[0]][$cod] ?? 0) + 1;
                if (!isset($lastAt[$key][$cod]) || $at > $lastAt[$key][$cod]) $lastAt[$key][$cod] = $at;
            }
            $r = &$buckets[$key][$cod];
            $r ??= self::emptyCounts();
            $this->tally($r, $o, $now, $rates, $key, $asOf !== null);
            unset($r);
        }

        return $this->finish($buckets, $labels, $daily, $lastAt, $price, $now);
    }

    /**
     * Ang bilang ng isang order sa bucket nito (page+item+presyo): orders, at kung may J&T state, ang class nito, ang edad
     * hanggang $now at ang p(edad) kapag nasa biyahe pa. Iisa ang ginagamit ng rows() at ng dayPart(), kaya pareho ang bilang.
     */
    private function tally(array &$r, object $o, Carbon $now, array $rates, string $key, bool $asOf): void
    {
        $r['orders']++;

        $class = $asOf ? $this->classAt($o, $now) : self::statusClass($o->status);
        if ($class === null) {
            $r['unmatched']++;
            return;
        }
        $r['matched']++;
        $age = $o->submission_time ? max(0, (int) floor(($now->timestamp - Carbon::parse($o->submission_time, self::TZ)->timestamp) / 86400)) : 0;
        if ($class === 'D') $r['delivered']++;
        if ($class === 'R') $r['returned']++;
        if ($class === 'F') $r['for_return']++;
        if ($class === 'T') {
            $r['in_transit']++;
            $r['transit_age_sum'] += $age;
            $p = $this->p($rates, $key, $age);
            if ($p === null) $r['no_rate'] = true; else $r['transit_rts'] += $p;
        }
        if (($class === 'D' || $class === 'R') && $age >= self::MAX_AGE) {
            $r['resolved_old']++;
            if ($class === 'R') $r['returned_old']++;
        }
    }

    /** Mula sa mga bucket: ang mga row (ayon sa $price), ang projection at ang Set RTS / huling nag-set. Ang buntot ng rows(). */
    private function finish(array $buckets, array $labels, array $daily, array $lastAt, string|array|null $price, Carbon $now): array
    {
        $rows = [];
        foreach ($buckets as $key => $byPrice) {
            if ($price === null) {
                $rows[$key] = $labels[$key] + self::sumCounts($byPrice);
                continue;
            }
            $pick = ($price === 'latest' || $price === 'latest_complete')
                ? (isset($daily[$key]) ? self::latestPrice($price === 'latest_complete' ? self::completeDays($daily[$key], $now) : $daily[$key], $lastAt[$key]) : null)
                : (array_key_exists($key, $price) ? $price[$key] : false);
            if ($pick === false) {
                // Walang naitalang presyo para sa key na ito (hal. day row bago nagkaroon ng presyo): lahat, gaya noon.
                $rows[$key] = $labels[$key] + self::sumCounts($byPrice) + ['price' => null];
                continue;
            }
            $rows[$key] = $labels[$key] + ($pick !== null ? self::atPrice($byPrice, (int) $pick) : self::emptyCounts())
                + ['price' => $pick !== null ? (int) $pick : null];
        }

        $set = $this->setRts($now->toDateString());
        $by = $this->lastSetBy();
        foreach ($rows as $key => &$r) {
            $m = $r['matched'];
            $r['projected_rts'] = ($m > 0 && !$r['no_rate'])
                ? round(($r['returned'] + $r['for_return'] + $r['transit_rts']) / $m * 100, 2) : null;
            $r['in_transit_pct'] = $m > 0 ? round($r['in_transit'] / $m * 100, 2) : null;
            $r['in_transit_age'] = $r['in_transit'] > 0 ? round($r['transit_age_sum'] / $r['in_transit'], 1) : null;
            $r['actual_rts'] = $r['resolved_old'] > 0 ? round($r['returned_old'] / $r['resolved_old'] * 100, 2) : null;
            $r['error_pts'] = $r['projected_rts'] !== null
                ? self::expectedError($r['in_transit'] > 0 ? $r['transit_age_sum'] / $r['in_transit'] : self::MAX_AGE, $r['projected_rts'], $m) : null;
            // Spec 376: Set RTS only from the setting at this row's exact price; a row without one price has none.
            $r['set_rts'] = isset($r['price']) ? ($set[$key][$r['price']] ?? null) : null;
            $r['gap'] = ($r['set_rts'] !== null && $r['projected_rts'] !== null) ? round($r['set_rts'] - $r['projected_rts'], 2) : null;
            $r['gap_abs'] = $r['gap'] !== null ? abs($r['gap']) : null;
            $r['gap_ratio'] = self::gapRatio($r['gap_abs'], $r['error_pts'], $m);
            // The log has no price: the last RTS change of the page+item, shown only when there is a Set RTS (known limit).
            $r['set_by'] = $r['set_rts'] !== null ? ($by[$key]['by'] ?? null) : null;
            $r['set_at'] = $r['set_rts'] !== null ? ($by[$key]['at'] ?? null) : null;
            unset($r['transit_age_sum'], $r['resolved_old'], $r['returned_old'], $r['transit_rts'], $r['no_rate']);
        }
        unset($r);

        return $rows;
    }

    /**
     * Spec 326: ang mga bilang ng rows() para sa mga order ng isang araw (ts_date = $day), ngayon, kasalukuyang status at
     * naka-save na rate, para maitago bawat araw at mapagsama sa rowsFromDayParts(). Ang waybill na nasa ibang araw din ay
     * hiwalay (x): sa range, ang pinakaunang araw nito lang ang bibilang, gaya ng iisang pagbasa ng rows() (ts_date, id).
     *
     * @return array{b: array, x: array, l: array} b = itemKey => [presyo => bilang], x = waybill => [k, c, r, l], l = labels
     */
    public function dayPart(string $day, ?string $view = null): array
    {
        $now = Carbon::now(self::TZ);
        $rates = $this->rates();
        $aliases = new ItemAliasResolver();

        // Spec 368b: the company's pages (the day parts are kept per company by SummaryDays). Spec 368i: per view
        // (CompanyView: a company, or ALL for the owner); null is the current company, as before.
        $view ??= \App\Support\Company::current();
        $cross = \App\Support\CompanyView::orders(DB::table('macro_output as mo'), 'mo.PAGE', $view)
            ->join('macro_output as m2', 'm2.waybill', '=', 'mo.waybill')
            ->whereBetween('mo.ts_date', [$day, $day])
            ->whereNotNull('mo.waybill')->where('mo.waybill', '!=', '')
            ->where('m2.ts_date', '!=', $day)
            ->distinct()->pluck('mo.waybill')->flip()->all();

        $q = \App\Support\CompanyView::orders(DB::table('macro_output as mo'), 'mo.PAGE', $view)
            ->leftJoin('from_jnts as j', 'j.waybill_number', '=', 'mo.waybill')
            ->whereBetween('mo.ts_date', [$day, $day])
            ->whereNotNull('mo.waybill')->where('mo.waybill', '!=', '')
            ->orderBy('mo.id')
            ->select(['mo.id', 'mo.ts_date', 'mo.COD', 'mo.waybill', 'mo.PAGE', 'mo.ITEM_NAME', 'j.status', 'j.submission_time']);

        $b = [];
        $x = [];
        $labels = [];
        $seen = [];
        foreach ($q->cursor() as $o) {
            if (isset($seen[$o->waybill])) continue;
            $seen[$o->waybill] = true;

            $key = self::itemKey((string) $o->PAGE, (string) $o->ITEM_NAME, $aliases);
            $label = ['page' => trim((string) $o->PAGE), 'item' => trim((string) $o->ITEM_NAME)];
            $cod = self::price($o->COD);
            if (isset($cross[$o->waybill])) {
                $c = self::emptyCounts();
                $this->tally($c, $o, $now, $rates, $key, false);
                $x[(string) $o->waybill] = ['k' => $key, 'c' => $cod, 'r' => $c, 'l' => $label];
                continue;
            }
            $labels[$key] ??= $label;
            $r = &$b[$key][$cod];
            $r ??= self::emptyCounts();
            $this->tally($r, $o, $now, $rates, $key, false);
            unset($r);
        }

        return ['b' => $b, 'x' => $x, 'l' => $labels];
    }

    /**
     * Spec 326: ang rows($from, $to) (lahat ng presyo) mula sa mga dayPart() ng mga araw ng range: pinagsamang bilang, ang
     * waybill na nasa ilang araw ay sa pinakaunang araw lang, tapos ang parehong buntot (finish) ng rows().
     *
     * @param array<string, array> $parts day => dayPart()
     */
    public function rowsFromDayParts(array $parts): array
    {
        ksort($parts);
        $buckets = [];
        $labels = [];
        $counted = [];
        $add = function (string $key, int $cod, array $c) use (&$buckets) {
            if (!isset($buckets[$key][$cod])) {
                $buckets[$key][$cod] = $c;
                return;
            }
            foreach ($c as $f => $v) $buckets[$key][$cod][$f] = $f === 'no_rate' ? ($buckets[$key][$cod][$f] || $v) : $buckets[$key][$cod][$f] + $v;
        };
        foreach ($parts as $p) {
            foreach ($p['l'] ?? [] as $key => $l) $labels[$key] ??= $l;
            foreach ($p['b'] ?? [] as $key => $byCod) {
                foreach ($byCod as $cod => $c) $add((string) $key, (int) $cod, $c);
            }
            foreach ($p['x'] ?? [] as $wb => $e) {
                if (isset($counted[$wb])) continue;
                $counted[$wb] = true;
                $labels[$e['k']] ??= $e['l'];
                $add($e['k'], (int) $e['c'], $e['r']);
            }
        }

        return $this->finish($buckets, $labels, [], [], null, Carbon::now(self::TZ));
    }

    /**
     * COD ng order sa buong piso, gaya ng basa ng owner page sa MySQL: tanggal ang ₱, comma at espasyo, tapos ang numero
     * sa simula lang (ang "499+50sf" ay 499, hindi 49950). 0 kapag wala o hindi numero.
     */
    public static function price(mixed $cod): int
    {
        $s = str_replace(['₱', ',', ' '], '', (string) $cod);

        return preg_match('/^\d+(\.\d+)?/', $s, $m) ? (int) round((float) $m[0]) : 0;
    }

    /**
     * Ang pinakabagong presyo: ang pinakamadalas na COD sa pinakabagong araw ng order (hindi ang iisang pinakabagong
     * order, para hindi ito maitakda ng isang 2-piraso, typo o kasabay na promo). Tabla → ang mas marami sa huling 3 araw
     * ng order, tapos ang may mas bagong order. $daily: [ts_date => [presyo => bilang]], $lastAt: [presyo => [ts_date, id]].
     */
    public static function latestPrice(array $daily, array $lastAt): ?int
    {
        if (!$daily) return null;
        krsort($daily, SORT_STRING);
        $counts = reset($daily);
        $cands = array_keys($counts, max($counts), true);
        if (count($cands) > 1) {
            $three = array_slice($daily, 0, 3, true);
            $sum = fn ($p) => array_sum(array_map(fn ($day) => $day[$p] ?? 0, $three));
            $best = max(array_map($sum, $cands));
            $cands = array_values(array_filter($cands, fn ($p) => $sum($p) === $best));
        }
        usort($cands, fn ($a, $b) => $lastAt[$b] <=> $lastAt[$a]);

        return (int) $cands[0];
    }

    /**
     * Spec 376: the days of $daily before $now's day (today is still partial: a morning of 2-piece orders must not
     * decide the price). Only today's orders: today, as there is no earlier day to read.
     */
    private static function completeDays(array $daily, Carbon $now): array
    {
        $done = array_filter($daily, fn ($day) => (string) $day < $now->toDateString(), ARRAY_FILTER_USE_KEY);

        return $done ?: $daily;
    }

    /** Bilang ng mga order sa presyong iyon at sa mga buong multiple nito (2×, 3×: ilang piraso sa isang order). */
    private static function atPrice(array $byPrice, int $p): array
    {
        $parts = array_filter($byPrice, fn ($c, $cod) => $p > 0 && $cod >= $p && $cod % $p === 0, ARRAY_FILTER_USE_BOTH);

        return self::sumCounts($parts);
    }

    private static function emptyCounts(): array
    {
        return [
            'orders' => 0, 'unmatched' => 0, 'matched' => 0, 'delivered' => 0, 'returned' => 0, 'for_return' => 0,
            'in_transit' => 0, 'transit_age_sum' => 0, 'resolved_old' => 0, 'returned_old' => 0, 'transit_rts' => 0.0, 'no_rate' => false,
        ];
    }

    /** Pinagsamang bilang ng lahat ng presyo. */
    private static function sumCounts(array $byPrice): array
    {
        $sum = self::emptyCounts();
        foreach ($byPrice as $c) {
            foreach ($c as $f => $v) $sum[$f] = $f === 'no_rate' ? ($sum[$f] || $v) : $sum[$f] + $v;
        }

        return $sum;
    }

    /** Karaniwang error (puntos) ng projection ayon sa average na edad ng mga in transit, mula sa backtest: ~3 sa day 3, ~1 sa day 5, ~0.5 sa day 7 pataas. */
    public static function errorPts(float $meanAge): float
    {
        return $meanAge <= 4 ? 3.0 : ($meanAge <= 6 ? 1.0 : 0.5);
    }

    /**
     * Inaasahang error (puntos) ng projection: sqrt(e_edad² + (100·sqrt(p(1−p)/matched))²) — ang edad ng mga in transit
     * at ang kulang na sample (mas kaunting order = mas malaki).
     */
    public static function expectedError(float $meanAge, float $projectedPct, int $matched): float
    {
        $p = min(max($projectedPct / 100, 0.0), 1.0);
        $sampling = $matched > 0 ? 100 * sqrt($p * (1 - $p) / $matched) : 100.0;

        return round(sqrt(self::errorPts($meanAge) ** 2 + $sampling ** 2), 2);
    }

    /** gap_abs ÷ error; null kapag kulang ang data o wala pang MIN_MATCHED_FLAG na order (para hindi tamaan ng CF rule). */
    public static function gapRatio(?float $gapAbs, ?float $errorPts, int $matched): ?float
    {
        if ($gapAbs === null || !$errorPts || $matched < self::MIN_MATCHED_FLAG) return null;

        return round($gapAbs / $errorPts, 2);
    }

    /** p ng RTS para sa In Transit na order na $age araw na: rate ng item, kung wala ay pooled (pinakamalapit na mas bata). */
    private function p(array $rates, string $key, int $age): ?float
    {
        $age = min($age, self::MAX_AGE);
        if (isset($rates['items'][$key][$age])) return (float) $rates['items'][$key][$age]['p'];
        for ($a = $age; $a >= 0; $a--) {
            if (isset($rates['pooled'][$a])) return (float) $rates['pooled'][$a]['p'];
        }
        for ($a = $age + 1; $a <= self::MAX_AGE; $a++) {
            if (isset($rates['pooled'][$a])) return (float) $rates['pooled'][$a]['p'];
        }

        return null;
    }

    /** status_logs → listahan ng [to, batch_at] na nakaayos ayon sa batch_at. */
    private function logs(?string $json): array
    {
        $j = json_decode((string) $json, true);
        $out = [];
        foreach (is_array($j) ? $j : [] as $e) {
            if (is_array($e) && !empty($e['batch_at']) && !empty($e['to'])) $out[] = [(string) $e['to'], (string) $e['batch_at']];
        }
        usort($out, fn ($a, $b) => strcmp($a[1], $b[1]));

        return $out;
    }

    /** State (D/R/F/T) sa oras na $at: ang huling log na hindi lampas dito; walang log pa = T (kakahulog pa lang). */
    private function stateAt(array $logs, string $at): string
    {
        $state = 'T';
        foreach ($logs as [$to, $batchAt]) {
            if ($batchAt > $at) break;
            $state = self::statusClass($to) ?? $state;
        }

        return $state;
    }

    /** State (D/R/F/T) ng order sa oras na $at mula sa status logs; null kung wala itong J&T state o hindi pa nai-submit noon. */
    private function classAt(object $o, Carbon $at): ?string
    {
        if (self::statusClass($o->status) === null || !$o->submission_time || Carbon::parse($o->submission_time, self::TZ)->gt($at)) return null;

        return $this->stateAt($this->logs($o->status_logs), $at->toDateTimeString());
    }

    /**
     * Set RTS% bawat page+item at presyo noong $date: [key][mode_cod_int] => RTS (pinakabagong effective_date na ≤ $date,
     * may RTS). Spec 376: a price is its own offer, so only the setting at the exact price counts.
     */
    private function setRts(string $date): array
    {
        if (!Schema::hasTable('page_item_settings')) return [];
        $aliases = new ItemAliasResolver();
        $out = [];
        $q = \App\Models\PageItemSetting::table()->whereNotNull('rts_pct') // spec 368b, 368l (i): the company's own rows
            ->whereNotNull('mode_cod_int')
            ->where('effective_date', '<=', $date)
            ->orderByDesc('effective_date')->orderByDesc('id')
            ->select('page_name', 'item_name', 'rts_pct', 'mode_cod_int');
        foreach ($q->cursor() as $s) {
            $out[self::itemKey((string) $s->page_name, (string) $s->item_name, $aliases)][(int) $s->mode_cod_int] ??= (float) $s->rts_pct;
        }

        return $out;
    }

    /** Huling nag-set (tunay na nagbago ang RTS, hindi carry ng promo/remark save) bawat page+item, mula sa log. */
    private function lastSetBy(): array
    {
        if (!Schema::hasTable('page_item_settings_log')) return [];
        $aliases = new ItemAliasResolver();
        $hasScope = Schema::hasColumn('page_item_settings_log', 'scope');
        $select = ['l.page_name', 'l.item_name', 'l.old_rts_pct', 'l.new_rts_pct', 'l.user_email', 'l.created_at',
            DB::raw('COALESCE(ep.name, u.name) AS user_name')];
        if ($hasScope) $select[] = 'l.scope';

        $out = [];
        $q = \App\Services\ItemSettingsLog::scope(DB::table('page_item_settings_log as l'), 'l.page_name') // spec 368b, 368l (i): the company's own rows
            ->leftJoin('users as u', 'u.email', '=', 'l.user_email')
            ->leftJoin('employee_profiles as ep', 'ep.user_id', '=', 'u.id')
            ->whereNotNull('l.new_rts_pct')
            ->orderByDesc('l.id')
            ->select($select);
        foreach ($q->cursor() as $l) {
            if ($l->old_rts_pct !== null && (float) $l->old_rts_pct === (float) $l->new_rts_pct) continue;
            if ($hasScope && in_array((string) ($l->scope ?? ''), ['promo', 'cogs'], true)) continue;
            $key = self::itemKey((string) $l->page_name, (string) $l->item_name, $aliases);
            if (isset($out[$key])) continue;
            $name = trim((string) ($l->user_name ?? ''));
            if ($name === '') $name = trim(explode('@', (string) $l->user_email)[0]);
            $out[$key] = ['by' => $name, 'at' => (string) $l->created_at];
        }

        return $out;
    }
}
