<?php

namespace App\Services\OrderEncode;

use App\Jobs\SendOrderToTelesms;
use App\Models\MacroOutput;
use App\Services\Chatbot\ForbeastSite;
use App\Services\OrderPhone;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 314: ang bawat bagong order (macro_output row, mula sa apat na daan: Upload to macro, Encode order, at ang dalawang
 * import ng sheet) ay ipinapadala sa TeleSMS, na tumatawag sa customer para sa confirmation. Isang POST kada row
 * (external_id <site>-mo-<id>, ang ref ng ForbeastOrders), sa sariling job pagkatapos ng commit, kaya ang paggawa ng order ay
 * hindi kailanman naghihintay o pumapalya dahil sa TeleSMS.
 *
 * Ang estado ay nasa row mismo (telesms_state, telesms_sent_at), isinusulat sa query builder na walang updated_at: ang mga
 * ?since= na nagbabasa ng macro_output ay hindi dapat makakita ng "nabagong order" dahil lang sa padalang ito. Ang bawat sulat
 * ay kondisyonal sa dating estado, kaya ang dobleng dispatch o lumang job ay walang nagagalaw.
 *
 * Mga bantay laban sa pagtawag sa lumang order: walang go-live = walang ipinapadala; ang row na nagawa bago ang go-live, o
 * may TIMESTAMP na lampas 24 oras (o hindi mabasa), ay hindi ipinapadala at walang estado.
 * Ang sagot ng TeleSMS ay untrusted: ang status, ang reason at ang pangalan ng mga field lang ang binabasa, nililinis.
 */
class TelesmsOrders
{
    public const PROVIDER = 'telesms';
    public const KEY = 'order_calls';

    public const QUEUED = 'queued';
    public const SENT = 'sent';
    public const PAUSED = 'paused';
    public const GAVE_UP = 'gave_up';
    public const INVALID_PHONE = 'skipped:invalid_phone';
    public const CANNOT_PROCEED = 'skipped:cannot_proceed';
    public const PAGE_OFF = 'skipped:page_off';
    public const NO_NAME = 'skipped:no_name';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';

    public const PATH = '/api/v1/voice-notices/orders';
    public const PAUSE_KEY = 'telesms-orders:paused';
    /** Naitala na may na-pause: ang unang tinanggap pagkatapos ay nagpapadala ulit ng lahat ng naka-pause. */
    public const PAUSED_ROWS_KEY = 'telesms-orders:has-paused';

    private const STATE_LENGTH = 191;
    private const RESUME_BATCH = 500;
    private const COLUMNS = ['id', 'PAGE', 'FULL NAME', 'fb_name', 'PHONE NUMBER', 'ITEM_NAME', 'COD', 'TIMESTAMP', 'STATUS', 'telesms_state', 'created_at'];

    /** Naroon na ang mga column (ang true lang ang tinatandaan: ang deploy na nauna ang code sa migration ay susubok ulit). */
    private static bool $ready = false;

    public function __construct(private PageSettings $settings)
    {
    }

    public static function configured(): bool
    {
        return trim((string) config('services.telesms.url')) !== '' && trim((string) config('services.telesms.order_feed_key')) !== '';
    }

    /** Ang go-live: ang mga row na nagawa mula noon lang. null = nakapatay. */
    public static function since(): ?Carbon
    {
        $raw = trim((string) config('telesms.order_feed.since'));
        if ($raw === '') return null;
        try {
            return Carbon::parse($raw, 'Asia/Manila');
        } catch (Throwable) {
            return null;
        }
    }

    public static function retryHours(): int
    {
        return max(1, (int) config('telesms.order_feed.retry_hours', 6));
    }

    public static function pauseMinutes(): int
    {
        return max(1, (int) config('telesms.order_feed.pause_minutes', 15));
    }

    public static function ready(): bool
    {
        if (self::$ready) return true;

        return self::$ready = Schema::hasColumn('macro_output', 'telesms_state') && Schema::hasColumn('macro_output', 'telesms_sent_at');
    }

    /** Naka-on ba ang page (page_settings telesms.order_calls = on)? Walang setting = off. */
    public function on(string $page): bool
    {
        return trim($page) !== '' && strtolower(trim((string) $this->settings->get($page, self::PROVIDER, self::KEY))) === 'on';
    }

    /** Ang TIMESTAMP ng row (H:i d-m-Y, oras ng Manila); null kapag hindi mabasa. */
    public static function orderedAt(?string $timestamp): ?Carbon
    {
        $t = trim((string) $timestamp);
        if (!preg_match('/^\d{2}:\d{2} \d{2}-\d{2}-\d{4}$/', $t)) return null;
        try {
            $at = Carbon::createFromFormat('!H:i d-m-Y', $t, 'Asia/Manila');
        } catch (Throwable) {
            return null;
        }

        return $at && $at->format('H:i d-m-Y') === $t ? $at : null;
    }

    /** Bago ba ang order: nagawa ang row mula sa go-live, at ang TIMESTAMP ay hindi lampas sa max_age_hours. */
    public static function fresh(MacroOutput $row): bool
    {
        $since = self::since();
        $at = self::orderedAt($row->TIMESTAMP);
        if ($since === null || !$row->created_at || $row->created_at->lt($since) || $at === null) return false;

        return $at->gte(now()->subHours(max(1, (int) config('telesms.order_feed.max_age_hours', 24))));
    }

    /**
     * Tinatawag pagkatapos maisulat ang bagong row ng order (sa loob pa ng transaction ng daan). Hindi kailanman nagpapabagsak
     * o nagpapabagal ng paggawa ng order: isang UPDATE kada row at ang job ay pagkatapos ng commit. @return bool true = naka-queue
     */
    public function queue(MacroOutput $row): bool
    {
        try {
            if (!self::configured() || !$row->exists || !self::fresh($row) || !$this->on((string) $row->PAGE) || !self::ready()) return false;
            if (OrderPhone::website((string) $row->{'PHONE NUMBER'}) === '') {
                $this->write((int) $row->id, ['telesms_state' => self::INVALID_PHONE], null);

                return false;
            }
            // Ang kondisyonal na sulat ang bantay sa dobleng dispatch: ang row na may estado na ay walang ikalawang job.
            if (!$this->write((int) $row->id, ['telesms_state' => self::QUEUED], null)) return false;
            self::dispatch((int) $row->id, self::until($row->created_at));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Ang padala ng job. @return array{result: string, reason: ?string} result: sent | skipped | failed | paused | retry
     */
    public function send(int $rowId, bool $probe = false): array
    {
        $row = MacroOutput::query()->whereKey($rowId)->first(self::COLUMNS);
        if (!$row) return ['result' => self::SKIPPED, 'reason' => 'row gone'];
        if ($row->telesms_state !== self::QUEUED) return ['result' => self::SKIPPED, 'reason' => 'not queued (' . $row->telesms_state . ')'];
        // Walang URL o key ngayon (hal. tinanggal sa env): naiiwang queued, makikita bilang stuck; walang tawag.
        if (!self::configured()) return ['result' => self::SKIPPED, 'reason' => 'not configured'];

        if (!$this->on((string) $row->PAGE)) return $this->finish($rowId, self::PAGE_OFF);
        if (mb_strtoupper(trim((string) $row->STATUS)) === 'CANNOT PROCEED') return $this->finish($rowId, self::CANNOT_PROCEED);
        $body = $this->payload($row);
        if ($body['customer_phone'] === '') return $this->finish($rowId, self::INVALID_PHONE);
        if ($body['customer_name'] === '') return $this->finish($rowId, self::NO_NAME);

        if (!$probe && Cache::has(self::PAUSE_KEY)) return $this->pause($rowId, 'paused');

        try {
            $res = Http::withToken((string) config('services.telesms.order_feed_key'))->acceptJson()->asJson()
                ->connectTimeout(5)->timeout(max(1, (int) config('telesms.order_feed.timeout', 10)))
                ->post(rtrim(trim((string) config('services.telesms.url')), '/') . self::PATH, $body);
        } catch (ConnectionException) {
            return ['result' => 'retry', 'reason' => 'TeleSMS did not answer'];
        } catch (Throwable $e) {
            report($e);

            return ['result' => 'retry', 'reason' => 'TeleSMS did not answer'];
        }

        $status = $res->status();
        $json = self::json($res->body());
        if ($res->successful()) {
            if (($json['status'] ?? null) === 'ignored') {
                $reason = is_string($json['reason'] ?? null) ? self::slug($json['reason']) : '';

                return $this->finish($rowId, 'skipped:telesms_' . ($reason !== '' ? $reason : 'ignored'));
            }
            $done = $this->finish($rowId, self::SENT, ['telesms_sent_at' => now()]);
            Cache::forget(self::PAUSE_KEY);
            if (Cache::pull(self::PAUSED_ROWS_KEY)) $this->resume();

            return $done;
        }
        if ($status === 401 || $status === 403) {
            Cache::put(self::PAUSE_KEY, true, now()->addMinutes(self::pauseMinutes()));

            return $this->pause($rowId, 'HTTP ' . $status);
        }
        // 404: ang daan sa TeleSMS ay wala pa (hal. hindi pa naka-deploy ang endpoint), hindi pagtanggi sa order: inuulit.
        if ($status === 404 || $status === 408 || $status === 429 || $status >= 500) return ['result' => 'retry', 'reason' => 'HTTP ' . $status];

        $state = self::FAILED . ':' . $status;
        if ($status === 422 && ($fields = self::fields($json))) $state .= ':' . implode(',', $fields);

        return $this->finish($rowId, mb_substr($state, 0, self::STATE_LENGTH));
    }

    /** Lampas na sa oras ng retry (ang failed() ng job): gave_up, kapag queued pa. */
    public function gaveUp(int $rowId): void
    {
        try {
            $this->write($rowId, ['telesms_state' => self::GAVE_UP], self::QUEUED);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Ang "Resend" ng admin sa failed o gave_up na order: bagong job na may bagong 6 oras. Hindi na tinitingnan ang go-live at
     * ang 24 oras (sinadya ng admin, isang order), pero ang page, ang phone at ang CANNOT PROCEED ay tinitingnan pa ng job.
     * @return bool false kapag hindi na maipapadala (nabago ang estado, o walang URL/key)
     */
    public function again(int $rowId): bool
    {
        $state = (string) MacroOutput::query()->whereKey($rowId)->value('telesms_state');
        if (!self::configured() || !self::resendable($state)) return false;
        if (!$this->write($rowId, ['telesms_state' => self::QUEUED], $state)) return false;
        self::dispatch($rowId, self::until(now()));

        return true;
    }

    /**
     * Ang "Resend" ng stuck (queued na walang job, hal. nawala sa queue): bagong job lang, walang sulat sa estado (queued na).
     * Ang dobleng job ay ligtas: ang ikalawa ay walang ginagawa kapag hindi na queued, at ang TeleSMS ay "duplicate".
     */
    public function redispatch(int $rowId): bool
    {
        if (!self::configured() || MacroOutput::query()->whereKey($rowId)->value('telesms_state') !== self::QUEUED) return false;
        self::dispatch($rowId, self::until(now()));

        return true;
    }

    public static function resendable(?string $state): bool
    {
        return $state === self::GAVE_UP || str_starts_with((string) $state, self::FAILED . ':');
    }

    /**
     * Ang bantay ng pause (telesms:orders-resume, kada 5 minuto): ang naka-pause na lampas na sa oras ng retry ay gave_up;
     * kapag lipas na ang pause, ang pinakaluma ay ipinapadala bilang probe (ang tinanggap ay nagpapadala ng lahat).
     * @return array{probes: int, gave_up: int}
     */
    public function probe(): array
    {
        $out = ['probes' => 0, 'gave_up' => 0];
        if (!self::ready()) return $out;
        $cut = now()->subHours(self::retryHours());
        foreach (self::pausedRows()->where('created_at', '<', $cut)->pluck('id') as $id) {
            if ($this->write((int) $id, ['telesms_state' => self::GAVE_UP], self::PAUSED)) $out['gave_up']++;
        }
        if (!self::configured() || Cache::has(self::PAUSE_KEY)) return $out;
        $first = self::pausedRows()->orderBy('id')->first(['id', 'created_at']);
        if ($first && $this->requeue((int) $first->id, $first->created_at, true)) $out['probes']++;

        return $out;
    }

    /** Ang body ayon sa kontrata (putol sa mga haba nito). */
    public function payload(MacroOutput $row): array
    {
        $name = self::cut((string) $row->{'FULL NAME'}, 120);
        if (trim($name) === '') $name = self::cut((string) $row->fb_name, 120);
        $at = self::orderedAt($row->TIMESTAMP) ?? ($row->created_at ? $row->created_at->copy() : now());

        $body = [
            'external_id' => ForbeastOrders::ref((int) $row->id),
            'source' => self::source(),
            'shop_name' => self::cut(trim((string) $row->PAGE), 120),
            'customer_name' => trim($name),
            'customer_phone' => OrderPhone::website((string) $row->{'PHONE NUMBER'}),
        ];
        $item = trim(self::cut(trim((string) $row->ITEM_NAME), 255));
        if ($item !== '') $body['item'] = $item;
        $cod = self::amount((string) $row->COD);
        if ($cod !== null) $body['cod_amount'] = $cod;
        $body['ordered_at'] = $at->setTimezone('Asia/Manila')->format('Y-m-d\TH:i:sP');

        return $body;
    }

    /** Ang source ng kontrata (likha o incepxion): ang site ng ref kapag isa sa dalawa, kung hindi ay ayon sa app.url. */
    public static function source(): string
    {
        $site = ForbeastOrders::site();

        return in_array($site, ['likha', 'incepxion'], true) ? $site : ForbeastSite::self();
    }

    /** Ang mga bilang kada araw ng order (ts_date) at estado, sa huling $days na araw. @return array<string, array<string, int>> */
    public static function stats(int $days = 14): array
    {
        $rows = MacroOutput::query()->toBase()->where('ts_date', '>=', now()->subDays(max(1, $days) - 1)->toDateString())->whereNotNull('telesms_state')
            ->groupBy('ts_date', 'telesms_state')->orderByDesc('ts_date')->get(['ts_date', 'telesms_state', DB::raw('COUNT(*) as n')]);
        $out = [];
        foreach ($rows as $r) {
            $day = substr((string) $r->ts_date, 0, 10);
            $out[$day][(string) $r->telesms_state] = ($out[$day][(string) $r->telesms_state] ?? 0) + (int) $r->n;
        }

        return $out;
    }

    private static function until(?Carbon $from): int
    {
        return ($from ? $from->copy() : now())->addHours(self::retryHours())->getTimestamp();
    }

    /** Ang mga naka-pause sa loob ng mga araw na maaaring may buhay pang padala (ang index ng ts_date muna). */
    private static function pausedRows()
    {
        return MacroOutput::query()->toBase()->where('ts_date', '>=', now()->subDays(2)->toDateString())->where('telesms_state', self::PAUSED);
    }

    /** Tinanggap na ang key: ang lahat ng naka-pause ay naka-queue ulit (parehong 6 oras mula sa pagkagawa ng row). */
    private function resume(): void
    {
        self::pausedRows()->orderBy('id')->limit(self::RESUME_BATCH)->get(['id', 'created_at'])
            ->each(fn ($r) => $this->requeue((int) $r->id, $r->created_at ? Carbon::parse($r->created_at) : null, false));
    }

    private function requeue(int $rowId, $createdAt, bool $probe): bool
    {
        if (!$this->write($rowId, ['telesms_state' => self::QUEUED], self::PAUSED)) return false;
        self::dispatch($rowId, self::until($createdAt ? Carbon::parse($createdAt) : null), $probe);

        return true;
    }

    /** @return array{result: string, reason: ?string} */
    private function finish(int $rowId, string $state, array $extra = []): array
    {
        $this->write($rowId, ['telesms_state' => $state] + $extra, self::QUEUED);
        $result = $state === self::SENT ? self::SENT : (str_starts_with($state, self::FAILED) ? self::FAILED : self::SKIPPED);

        return ['result' => $result, 'reason' => $state];
    }

    /** @return array{result: string, reason: ?string} */
    private function pause(int $rowId, string $why): array
    {
        $this->write($rowId, ['telesms_state' => self::PAUSED], self::QUEUED);
        Cache::forever(self::PAUSED_ROWS_KEY, true);

        return ['result' => self::PAUSED, 'reason' => $why];
    }

    /**
     * Kondisyonal na UPDATE sa query builder (hindi Eloquent): walang updated_at, at walang sulat kapag iba na ang estado.
     * $from null = ang row na wala pang estado.
     */
    private function write(int $rowId, array $values, ?string $from): bool
    {
        $q = MacroOutput::query()->toBase()->where('id', $rowId);
        $from === null ? $q->whereNull('telesms_state') : $q->where('telesms_state', $from);

        return $q->update($values) === 1;
    }

    /** Ang job, pagkatapos ng commit; ang pumalyang push ay hindi nagpapabagsak ng order (naiiwang queued, makikita bilang stuck). */
    private static function dispatch(int $rowId, int $until, bool $probe = false): void
    {
        DB::afterCommit(function () use ($rowId, $until, $probe) {
            try {
                SendOrderToTelesms::dispatch($rowId, $until, $probe);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** Ang COD bilang numero (>= 0, hanggang 2 decimal), walang kuwit, ₱ at espasyo; null kapag hindi numero. */
    private static function amount(string $raw): int|float|null
    {
        $p = str_replace([',', '₱', ' ', "\u{00A0}"], '', trim($raw));
        if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $p)) return null;

        return str_contains($p, '.') ? (float) $p : (int) $p;
    }

    private static function json(string $body): array
    {
        $j = json_decode($body, true);

        return is_array($j) ? $j : [];
    }

    /** Ang mga pangalan ng field na mali ayon sa 422 ("errors" o "fields", object o listahan), nililinis, hanggang 8. */
    private static function fields(array $json): array
    {
        $raw = is_array($json['errors'] ?? null) ? $json['errors'] : (is_array($json['fields'] ?? null) ? $json['fields'] : []);
        $names = array_is_list($raw) ? $raw : array_keys($raw);
        $clean = [];
        foreach ($names as $n) {
            if (!is_string($n)) continue;
            $n = (string) preg_replace('/[^a-z0-9_.]/', '', strtolower($n));
            if ($n !== '' && !in_array($n, $clean, true)) $clean[] = mb_substr($n, 0, 40);
        }

        return array_slice($clean, 0, 8);
    }

    private static function slug(string $text): string
    {
        return mb_substr((string) preg_replace('/[^a-z0-9_]/', '', strtolower(str_replace([' ', '-'], '_', trim($text)))), 0, 40);
    }

    /** Valid na UTF-8 at hanggang $length na character. */
    private static function cut(string $value, int $length): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) $value = (string) mb_scrub($value, 'UTF-8');

        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }
}
