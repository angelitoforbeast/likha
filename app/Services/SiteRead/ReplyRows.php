<?php

namespace App\Services\SiteRead;

use App\Models\BotcakeChat;
use App\Models\ChatbotReply;
use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\Gateways;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Spec 357 section 4: one day of Replies for the read API, read-only and separate from the staff screen
 * (ChatbotTabsController stays as it is). The day is the staff screen's day: sent_at is stored in Manila wall time
 * (config app.timezone), so the window is sent_at >= day 00:00 and < next day 00:00, with no UTC conversion.
 *
 * Columns are named one by one, so a new column can never leak. psid is read only to remove it from the row's own text.
 *
 * Two statements, because "newest id first" alone lets MySQL walk the primary key down from the newest row of the whole
 * table to reach an older day (measured: about 1 s per million newer rows). First the day's lowest and highest id from a
 * covering index on sent_at (exact: every row of the day lies between them), then the page inside that id range, which
 * the primary key reads directly. Both share one 3 s limit, set on each statement alone (no session setting changes,
 * so the next query keeps its usual limit).
 */
final class ReplyRows
{
    public const PER_PAGE = 100;
    public const LIMIT_MS = 3000;
    /** MySQL 3024 (max_execution_time), 1317 (interrupted), MariaDB 1969 (max_statement_time). */
    public const TIMEOUT_CODES = [3024, 1317, 1969];
    /** Spec 360: the (page_id, sent_at) index of migration 2026_10_23_100000, named for the day's bounds of a Page list. */
    public const PAGE_INDEX = 'chatbot_replies_page_id_sent_at_index';
    /** MySQL 1176 (key doesn't exist), MariaDB the same. */
    private const NO_INDEX_CODE = 1176;
    private const VIA_LABELS = [ChatbotProvider::BOTCAKE => 'Botcake', Gateways::FORBEAST => 'Forbeast', Gateways::INCEPXIONBOT => 'Incepxionbot'];

    /**
     * Up to 101 rows, newest id first, of the day and status, within the cursor's window when given.
     *
     * Spec 360: $pages limits both statements to the listed Pages (page_id is the Facebook Page id, as in pageMap()).
     * The ids are bound as ints (PageList::ints). The first statement names the (page_id, sent_at) index, so it reads
     * only the listed Pages' entries of that day: with 200 or more IN values MySQL estimates the ranges from index
     * statistics (eq_range_index_dive_limit, default 200) and, measured on 4M rows, then chose the (page_id, psid,
     * sent_at) index and read every day of the listed Pages (1.2 s, growing with the table). Its id range can only be the
     * same as or narrower than the whole day's, so the second statement never scans more than an unscoped one. If the
     * index is missing, the bounds are read again without the name (same rows, the planner's choice of index). A list
     * with no storable id reads nothing.
     * @param array<int, string>|null $pages
     * @throws ReplyRowsTooSlow
     */
    public function fetch(string $date, ?string $status, ?int $upper, ?int $last, ?array $pages = null): array
    {
        $ids = $pages === null ? null : PageList::ints($pages);
        if ($ids === []) return [];
        $day = Carbon::parse($date, 'Asia/Manila')->startOfDay()->timezone(config('app.timezone'));
        $next = $day->copy()->addDay();
        $started = hrtime(true);
        $left = fn (): int => self::LIMIT_MS - (int) ((hrtime(true) - $started) / 1e6);

        $range = fn (bool $named) => DB::table('chatbot_replies')->when($named, fn ($w) => $w->forceIndex(self::PAGE_INDEX))
            // Spec 366: no sender filter here. It is not in the index, so it would cost one primary-key read per row of the
            // day; the bounds of all rows contain the bounds of ours, and the page query below leaves other senders out.
            ->selectRaw('MIN(id) AS lo, MAX(id) AS hi')->where('sent_at', '>=', $day)->where('sent_at', '<', $next)
            ->when($ids !== null, fn ($w) => $w->whereIn('page_id', $ids));
        try {
            $bounds = self::run($range($ids !== null), $left())[0] ?? null;
        } catch (QueryException $e) {
            if ($ids === null || !self::noIndex($e)) throw $e;
            $bounds = self::run($range(false), $left())[0] ?? null;
        }
        if ($bounds === null || $bounds->lo === null) return [];

        $columns = ['id', 'page_id', 'psid', 'kind', 'status', 'content', 'error', 'sent_at'];
        if (ChatbotReply::hasVia()) $columns[] = 'via';
        if (ChatbotReply::hasRoute()) $columns[] = 'route';
        // Spec 368b: the current company's Pages only (none to leave out with one company: no clause). Only here, as with
        // the sender: the bounds of all rows contain the bounds of ours.
        $q = \App\Support\Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->select($columns)
            ->whereBetween('id', [(int) $bounds->lo, (int) $bounds->hi])
            ->where('sent_at', '>=', $day)->where('sent_at', '<', $next)
            ->when(ChatbotReply::hasLife(), fn ($w) => $w->where('sender', 'bot'))
            ->when($ids !== null, fn ($w) => $w->whereIn('page_id', $ids))
            ->when($status !== null, fn ($w) => $w->where('status', $status))
            ->when($upper !== null, fn ($w) => $w->where('id', '<=', $upper))
            ->when($last !== null, fn ($w) => $w->where('id', '<', $last))
            ->orderByDesc('id')->limit(self::PER_PAGE + 1);

        return self::run($q, $left());
    }

    /** @throws ReplyRowsTooSlow */
    private static function run(\Illuminate\Database\Query\Builder $q, int $ms): array
    {
        if ($ms < 1) throw new ReplyRowsTooSlow();
        try {
            return DB::select(self::limited($q->toSql(), $ms), $q->getBindings());
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), self::TIMEOUT_CODES, true)) throw new ReplyRowsTooSlow();
            throw $e;
        }
    }

    /** The named index doesn't exist (MySQL/MariaDB 1176; SQLite says "no such index"). */
    public static function noIndex(QueryException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === self::NO_INDEX_CODE || str_contains($e->getMessage(), 'no such index');
    }

    /** The limit on this one statement ($ms: what is left of the 3 s). */
    public static function limited(string $sql, int $ms = self::LIMIT_MS): string
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mariadb' || ($driver === 'mysql' && self::isMaria())) {
            return 'SET STATEMENT max_statement_time=' . number_format($ms / 1000, 3, '.', '') . ' FOR ' . $sql;
        }
        if ($driver === 'mysql') return preg_replace('/^select /i', 'select /*+ MAX_EXECUTION_TIME(' . $ms . ') */ ', $sql, 1);

        return $sql;
    }

    private static ?bool $maria = null;

    private static function isMaria(): bool
    {
        return self::$maria ??= str_contains(strtolower((string) DB::selectOne('SELECT VERSION() AS v')->v), 'mariadb');
    }

    /** One row of the API: exactly the 10 fields of the spec. */
    public static function row(object $r, array $pageNames): array
    {
        [$text, $cut] = ReplyText::build((string) $r->kind, $r->content === null ? null : (string) $r->content, $r->psid === null ? null : (string) $r->psid);
        [$reason, $http, $code] = ReplyError::of($r->error === null ? null : (string) $r->error);

        return [
            'time' => Carbon::parse((string) $r->sent_at, config('app.timezone'))->timezone('Asia/Manila')->format('Y-m-d\TH:i:sP'),
            'page' => (string) ($pageNames[(string) $r->page_id] ?? ('Page ' . $r->page_id)),
            'kind' => in_array($r->kind, ['send', 'manual', 'sheet'], true) ? $r->kind : 'other',
            'status' => (string) $r->status,
            'via_label' => self::viaLabel($r->via ?? null, $r->route ?? null),
            'text' => $text,
            'text_cut' => $cut,
            'error_reason' => $reason,
            'error_http' => $http,
            'error_code' => $code,
        ];
    }

    /** The staff screen's label: the address name on a non-default forbeast route, else the bot's name. */
    public static function viaLabel(?string $via, ?string $route): ?string
    {
        if ($via === null || !isset(self::VIA_LABELS[$via])) return null;
        // The route column holds a config key; anything else stored there is never shown.
        if ($route !== null && !preg_match('/^[a-z0-9_-]{1,30}$/D', $route)) $route = null;

        return ChatbotProvider::routeLabelOf($via, $route) ?? self::VIA_LABELS[$via];
    }

    public static function pageNames(): array
    {
        return BotcakeChat::pageMap();
    }
}
