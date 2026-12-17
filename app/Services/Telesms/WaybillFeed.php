<?php

namespace App\Services\Telesms;

use App\Models\AppSetting;
use App\Services\Jnt\JntRows;
use App\Services\OrderEncode\TelesmsOrders;
use App\Support\Company;
use App\Support\CompanyConfig;
use App\Support\CompanySetting;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 422: the company's J&T waybills (from_jnts) copied to its TeleSMS, new and changed rows, so the telemarketers get
 * their leads without the hand-uploaded J&T Excel. POST {telesms url}/api/v1/jnt-waybills with the company's TeleSMS URL
 * and order feed key (the same as the order feed, TelesmsOrders), Bearer auth, at most 500 rows a POST.
 *
 * The cursor: the company's rows are read in (updated_at, id) order after the stored (cursor_at, cursor_id); the cursor
 * moves to the last row of a batch only after TeleSMS answers 200. A row changed later gets a later updated_at, so it is
 * sent again (TeleSMS keeps one row per waybill). Rows written in the last settle_seconds wait for the next run: an import
 * may still be committing rows with an earlier updated_at beside them. The read's upper end is the earlier of this app's
 * clock and the database's (the J&T upload stamps updated_at with MySQL NOW()), so a row is never passed over.
 *
 * Company: the rows are the company's by JntRows::scope (host_scope; NULL or '' = the server's own company). Each read
 * is split per host_scope value of the company, so every one is an ordered range of idx_from_jnts_host_updated
 * (host_scope, updated_at, id) with no sort; the scope is still on every statement.
 *
 * State (per company, CompanySetting): telesms_waybills.enabled ('1' / '0', default off) and telesms_waybills.state (JSON:
 * the cursor, last successful send, rows sent today, last error, last rejected rows). The key and the phone numbers are
 * never stored or logged: an error reason from TeleSMS is cut short and its long digit runs masked.
 */
class WaybillFeed
{
    public const PATH = '/api/v1/jnt-waybills';
    public const ENABLED = 'telesms_waybills.enabled';
    public const STATE = 'telesms_waybills.state';
    public const INDEX = 'idx_from_jnts_host_updated';
    public const TABLE = 'from_jnts';

    /** The contract's row fields, in order (each a from_jnts column, except source_updated_at = updated_at). */
    public const FIELDS = ['waybill_number', 'submission_time', 'receiver', 'receiver_cellphone', 'sender', 'sender_phone', 'item_name',
        'item_weight', 'cod', 'valuation_fee', 'total_shipping_cost', 'payment_method', 'remarks', 'province', 'city', 'barangay',
        'address', 'status', 'signingtime', 'rts_reason', 'rider_name', 'rider_phone'];

    private const REASON_LENGTH = 200;
    private const REJECTED_KEPT = 5;

    public static function enabled(): bool
    {
        return in_array(strtolower(trim((string) self::setting(self::ENABLED))), ['1', 'on', 'true'], true);
    }

    /** The company has a TeleSMS URL and key (its own; another company never borrows the server's). */
    public static function configured(): bool
    {
        return TelesmsOrders::configured();
    }

    /** @return array{cursor_at: ?string, cursor_id: int, last_ok_at: ?string, day: ?string, sent_today: int, last_error: ?array, rejected: ?array} */
    public static function state(): array
    {
        $raw = json_decode((string) self::setting(self::STATE), true);
        $s = (is_array($raw) ? $raw : []) + ['cursor_at' => null, 'cursor_id' => 0, 'last_ok_at' => null, 'day' => null, 'sent_today' => 0, 'last_error' => null, 'rejected' => null];
        $s['cursor_id'] = (int) $s['cursor_id'];
        $s['sent_today'] = (int) $s['sent_today'];

        return $s;
    }

    /**
     * A stored value of the current company. Another company than the server's reads only its own row (as AiFollowups
     * does): never the server company's switch or cursor, which CompanySetting::readKey would fall back to.
     */
    private static function setting(string $key): ?string
    {
        $co = Company::current();
        if (!Company::single() && !Company::isDefault($co)) {
            $v = DB::table('app_settings')->where('key', CompanySetting::companyKey($key, $co))->value('value');

            return $v === null ? null : (string) $v;
        }
        $v = AppSetting::get($key);

        return $v === null ? null : (string) $v;
    }

    private static function save(array $state): void
    {
        AppSetting::set(self::STATE, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** The switch. The first time on, the copy starts start_days back; on again later goes on from the cursor. */
    public function setEnabled(bool $on): void
    {
        if ($on) $this->startCursor();
        AppSetting::set(self::ENABLED, $on ? '1' : '0');
    }

    private function startCursor(): array
    {
        $state = self::state();
        if ($state['cursor_at'] === null) {
            $state['cursor_at'] = now('Asia/Manila')->subDays(max(0, (int) config('telesms.waybill_feed.start_days', 60)))->format('Y-m-d H:i:s');
            $state['cursor_id'] = 0;
            self::save($state);
        }

        return $state;
    }

    /** The page's figures: the switch, last successful send, rows sent today (0 on a new day), last error and rejects. */
    public static function view(): array
    {
        $s = self::state();
        $fmt = fn (?string $at) => $at === null ? null : substr($at, 0, 16);

        return [
            'enabled' => self::enabled(),
            'configured' => self::configured(),
            'last_ok_at' => $fmt($s['last_ok_at']),
            'sent_today' => $s['day'] === now('Asia/Manila')->toDateString() ? $s['sent_today'] : 0,
            'last_error' => $s['last_error'] === null ? null : ['at' => $fmt($s['last_error']['at'] ?? null)] + $s['last_error'],
            'rejected' => $s['rejected'] === null ? null : ['at' => $fmt($s['rejected']['at'] ?? null)] + $s['rejected'],
            'cursor_at' => $fmt($s['cursor_at']),
        ];
    }

    /** Is the read's index in place? Without it every read would scan the whole table, so nothing is read. */
    public static function indexReady(): bool
    {
        try {
            return match (DB::getDriverName()) {
                'mysql', 'mariadb' => (bool) DB::selectOne('SELECT 1 AS x FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1', [self::TABLE, self::INDEX]),
                'sqlite' => in_array(self::INDEX, array_column(array_map(fn ($r) => (array) $r, DB::select('PRAGMA index_list(' . self::TABLE . ')')), 'name'), true),
                default => true,
            };
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * One run for the current company: up to batches_per_run POSTs of up to 500 rows after the cursor.
     * @return array{result: string, batches: int, rows: int, rejected: int, reason?: string}
     *         result: off | not_configured | no_index | done | stopped | retry
     */
    public function run(): array
    {
        $out = ['result' => 'done', 'batches' => 0, 'rows' => 0, 'rejected' => 0];
        if (!self::enabled()) return ['result' => 'off'] + $out;
        if (!self::configured()) return ['result' => 'not_configured'] + $out;
        $state = $this->startCursor();
        if (!self::indexReady()) {
            $this->fail($state, null, 'The from_jnts index ' . self::INDEX . ' is not built yet (the later/ migration of spec 422); nothing is read until it is.', 'no_index');

            return ['result' => 'no_index'] + $out;
        }

        $batch = max(1, min(500, (int) config('telesms.waybill_feed.batch', 500)));
        $max = max(1, (int) config('telesms.waybill_feed.batches_per_run', 20));
        $deadline = microtime(true) + max(10, (int) config('telesms.waybill_feed.max_run_seconds', 240));
        $upper = $this->upper();
        $rejected = ['count' => 0, 'first' => []];

        while ($out['batches'] < $max && microtime(true) < $deadline) {
            $rows = $this->read($state['cursor_at'], $state['cursor_id'], $upper, $batch);
            if ($rows === []) break;
            [$payload, $last] = $this->fit($rows);

            $sent = $this->post($payload);
            $out['batches']++;
            if ($sent['result'] !== 'ok') {
                $this->fail($state, $sent['status'], $sent['reason'], $sent['result']);

                return ['result' => $sent['result'], 'reason' => $sent['reason']] + $out;
            }

            // 200: the cursor moves past every row read for this batch (rows without a waybill number included).
            $today = now('Asia/Manila')->toDateString();
            $state['sent_today'] = ($state['day'] === $today ? $state['sent_today'] : 0) + count($payload);
            $state['day'] = $today;
            $state['cursor_at'] = self::stamp($last->updated_at);
            $state['cursor_id'] = (int) $last->id;
            $state['last_ok_at'] = now('Asia/Manila')->format('Y-m-d H:i:s');
            if ($sent['rejected'] !== []) {
                $rejected['count'] += count($sent['rejected']);
                $rejected['first'] = array_slice([...$rejected['first'], ...$sent['rejected']], 0, self::REJECTED_KEPT);
                $state['rejected'] = ['at' => $state['last_ok_at']] + $rejected;
            }
            self::save($state);
            $out['rows'] += count($payload);
            $out['rejected'] = $rejected['count'];
            if (count($rows) < $batch && $last === end($rows)) break; // the read came back short: nothing more for now
        }

        return $out;
    }

    /**
     * The company's rows after (cursor_at, cursor_id), up to $upper, in (updated_at, id) order, at most $limit.
     * @return list<object>
     */
    public function read(string $cursorAt, int $cursorId, string $upper, int $limit): array
    {
        $rows = [];
        foreach ($this->queries($cursorAt, $cursorId, $upper, $limit) as $q) foreach ($q->get() as $r) $rows[] = $r;
        usort($rows, fn ($a, $b) => [self::stamp($a->updated_at), (int) $a->id] <=> [self::stamp($b->updated_at), (int) $b->id]);

        return array_slice($rows, 0, $limit);
    }

    /**
     * The read's statements (public for the EXPLAIN test): per host_scope value of the company, the rows of the cursor's
     * own second after its id, and the rows of later seconds; each an ordered range of the index.
     * @return list<Builder>
     */
    public function queries(string $cursorAt, int $cursorId, string $upper, int $limit): array
    {
        $out = [];
        foreach (self::hostValues() as $host) {
            $same = JntRows::scope(DB::table(self::TABLE), '', Company::current());
            $same = $host === null ? $same->whereNull('host_scope') : $same->where('host_scope', $host);
            $later = clone $same;
            $out[] = $same->select(['id', 'updated_at', ...self::FIELDS])
                ->where('updated_at', $cursorAt)->where('id', '>', $cursorId)->where('updated_at', '<=', $upper)
                ->orderBy('updated_at')->orderBy('id')->limit($limit);
            $out[] = $later->select(['id', 'updated_at', ...self::FIELDS])
                ->where('updated_at', '>', $cursorAt)->where('updated_at', '<=', $upper)
                ->orderBy('updated_at')->orderBy('id')->limit($limit);
        }

        return $out;
    }

    /**
     * The host_scope values of the current company's rows, as JntRows::scope / Company::scopeHost keep them: the server's
     * own company has NULL, '' and its slug; another company its slug.
     * @return list<?string>
     */
    public static function hostValues(): array
    {
        $co = Company::current();

        return Company::isDefault($co) ? [null, '', $co] : [$co];
    }

    /** The read's upper end: settle_seconds before the earlier of this app's clock and the database's. */
    private function upper(): string
    {
        $now = now('Asia/Manila');
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            try {
                $db = Carbon::parse((string) DB::selectOne('SELECT NOW() AS n')->n, 'Asia/Manila');
                if ($db->lt($now)) $now = $db;
            } catch (Throwable) {
            }
        }

        return $now->subSeconds(max(0, (int) config('telesms.waybill_feed.settle_seconds', 120)))->format('Y-m-d H:i:s');
    }

    /**
     * The rows of one POST: as many of $rows (from the first) as keep the body under max_bytes, and the last row they
     * cover (the cursor's next place). A row without a waybill number is passed over (the contract needs one).
     * @return array{0: list<array>, 1: object}
     */
    private function fit(array $rows): array
    {
        $limit = max(10_000, (int) config('telesms.waybill_feed.max_bytes', 1_900_000));
        $n = count($rows);
        while (true) {
            $take = array_slice($rows, 0, $n);
            $payload = array_values(array_filter(array_map(fn ($r) => $this->row($r), $take)));
            if ($n === 1 || strlen($this->body($payload)) <= $limit) return [$payload, $take[$n - 1]];
            $n = max(1, intdiv($n, 2));
        }
    }

    private function body(array $payload): string
    {
        return (string) json_encode(['sent_at' => now('Asia/Manila')->format('Y-m-d H:i:s'), 'rows' => $payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** One row per the contract (strings, cod a number, the times Y-m-d H:i:s Manila), or null without a waybill number. */
    private function row(object $r): ?array
    {
        $wb = trim((string) $r->waybill_number);
        if ($wb === '') return null;
        $out = [];
        foreach (self::FIELDS as $f) {
            $v = $r->{$f} ?? null;
            $out[$f] = $v === null || (is_string($v) && trim($v) === '') ? null : (string) $v;
        }
        $out['waybill_number'] = $wb;
        $out['submission_time'] = $out['submission_time'] === null ? null : self::stamp($out['submission_time']);
        $out['signingtime'] = $out['signingtime'] === null ? null : self::stamp($out['signingtime']);
        $out['cod'] = self::number($out['cod']);
        $out['source_updated_at'] = self::stamp($r->updated_at);

        return $out;
    }

    /** "1,250.50" → 1250.5; not a number → null. */
    private static function number(?string $v): int|float|null
    {
        if ($v === null) return null;
        $clean = preg_replace('/[^0-9.\-]/', '', $v);
        if ($clean === '' || !is_numeric($clean)) return null;

        return $clean + 0;
    }

    /** A stored time as Y-m-d H:i:s (as written: the site's times are Manila). */
    private static function stamp(mixed $v): ?string
    {
        if ($v === null || $v === '') return null;
        try {
            return Carbon::parse((string) $v, 'Asia/Manila')->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * One POST. @return array{result: string, status: ?int, reason: string, rejected: list<array>}
     * result: ok | stopped (401/403/422 and other refusals) | retry (404/408/429/5xx/timeout)
     */
    private function post(array $payload): array
    {
        try {
            $res = Http::withToken((string) CompanyConfig::get('services.telesms.order_feed_key'))->acceptJson()
                ->withBody($this->body($payload), 'application/json')
                ->connectTimeout(5)->timeout(max(1, (int) config('telesms.waybill_feed.timeout', 30)))
                ->post(rtrim(trim((string) CompanyConfig::get('services.telesms.url')), '/') . self::PATH);
        } catch (ConnectionException) {
            return ['result' => 'retry', 'status' => null, 'reason' => 'TeleSMS did not answer (timeout); will try again at the next run.', 'rejected' => []];
        } catch (Throwable $e) {
            report($e);

            return ['result' => 'retry', 'status' => null, 'reason' => 'The send failed before TeleSMS answered; will try again at the next run.', 'rejected' => []];
        }

        $status = $res->status();
        $json = json_decode($res->body(), true);
        $json = is_array($json) ? $json : [];
        if ($status === 200) return ['result' => 'ok', 'status' => 200, 'reason' => '', 'rejected' => self::rejected($json['rejected'] ?? null)];
        if ($status === 401 || $status === 403) {
            return ['result' => 'stopped', 'status' => $status, 'reason' => 'TeleSMS refused the key (HTTP ' . $status . '); check the TeleSMS order feed key. Tried again at the next run.', 'rejected' => []];
        }
        if ($status === 404 || $status === 408 || $status === 429 || $status >= 500) {
            return ['result' => 'retry', 'status' => $status, 'reason' => 'TeleSMS did not take the batch now (HTTP ' . $status . '); will try again at the next run.', 'rejected' => []];
        }
        $why = self::clean(is_string($json['message'] ?? null) ? $json['message'] : '');

        return ['result' => 'stopped', 'status' => $status, 'reason' => 'TeleSMS refused the batch (HTTP ' . $status . ')' . ($why !== '' ? ': ' . $why : '.'), 'rejected' => []];
    }

    /** The rejected rows TeleSMS listed (untrusted): waybill number and a cleaned reason each. */
    private static function rejected(mixed $list): array
    {
        if (!is_array($list)) return [];
        $out = [];
        foreach ($list as $r) {
            if (!is_array($r)) continue;
            $out[] = ['waybill_number' => mb_substr(trim((string) (is_scalar($r['waybill_number'] ?? null) ? $r['waybill_number'] : '')), 0, 60),
                'reason' => self::clean(is_scalar($r['reason'] ?? null) ? (string) $r['reason'] : '')];
        }

        return $out;
    }

    /** A reason from TeleSMS made safe to keep: one line, phone-like digit runs masked, cut short. */
    private static function clean(string $s): string
    {
        $s = (string) preg_replace('/\s+/u', ' ', strip_tags($s));
        $s = (string) preg_replace('/\+?\d[\d\s\-]{5,}\d/', '[number]', $s);
        $key = (string) CompanyConfig::get('services.telesms.order_feed_key');
        if ($key !== '') $s = str_replace($key, '[key]', $s);

        return mb_substr(trim($s), 0, self::REASON_LENGTH);
    }

    private function fail(array $state, ?int $status, string $reason, string $result): void
    {
        $state['last_error'] = ['at' => now('Asia/Manila')->format('Y-m-d H:i:s'), 'status' => $status, 'reason' => mb_substr($reason, 0, self::REASON_LENGTH)];
        self::save($state);
        try {
            Log::warning('TELESMS_WAYBILLS_FAILED', ['company' => Company::current(), 'result' => $result, 'status' => $status, 'reason' => $state['last_error']['reason']]);
        } catch (Throwable) {
        }
    }
}
