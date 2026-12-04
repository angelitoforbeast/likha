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
 * Spec 354 section 4: one day of Replies for the read API, read-only and separate from the staff screen
 * (ChatbotTabsController stays as it is). The day is the staff screen's day: sent_at is stored in Manila wall time
 * (config app.timezone), so the window is sent_at >= day 00:00 and < next day 00:00, with no UTC conversion.
 *
 * Columns are named one by one, so a new column can never leak. psid is read only to remove it from the row's own text.
 * The statement alone is limited to 3 s on MySQL or MariaDB; no session setting changes, so the next query keeps its
 * usual limit.
 */
final class ReplyRows
{
    public const PER_PAGE = 100;
    public const LIMIT_MS = 3000;
    /** MySQL 3024 (max_execution_time), 1317 (interrupted), MariaDB 1969 (max_statement_time). */
    public const TIMEOUT_CODES = [3024, 1317, 1969];
    private const VIA_LABELS = [ChatbotProvider::BOTCAKE => 'Botcake', Gateways::FORBEAST => 'Forbeast', Gateways::INCEPXIONBOT => 'Incepxionbot'];

    /**
     * Up to 101 rows, newest id first, of the day and status, within the cursor's window when given.
     * @throws ReplyRowsTooSlow
     */
    public function fetch(string $date, ?string $status, ?int $upper, ?int $last): array
    {
        $day = Carbon::parse($date, 'Asia/Manila')->startOfDay()->timezone(config('app.timezone'));
        $columns = ['id', 'page_id', 'psid', 'kind', 'status', 'content', 'error', 'sent_at'];
        if (ChatbotReply::hasVia()) $columns[] = 'via';
        if (ChatbotReply::hasRoute()) $columns[] = 'route';
        $q = DB::table('chatbot_replies')->select($columns)
            ->where('sent_at', '>=', $day)->where('sent_at', '<', $day->copy()->addDay())
            ->when($status !== null, fn ($w) => $w->where('status', $status))
            ->when($upper !== null, fn ($w) => $w->where('id', '<=', $upper))
            ->when($last !== null, fn ($w) => $w->where('id', '<', $last))
            ->orderByDesc('id')->limit(self::PER_PAGE + 1);

        try {
            return DB::select(self::limited($q->toSql()), $q->getBindings());
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), self::TIMEOUT_CODES, true)) throw new ReplyRowsTooSlow();
            throw $e;
        }
    }

    /** The 3 s limit on this one statement. */
    public static function limited(string $sql): string
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mariadb' || ($driver === 'mysql' && self::isMaria())) {
            return 'SET STATEMENT max_statement_time=' . (self::LIMIT_MS / 1000) . ' FOR ' . $sql;
        }
        if ($driver === 'mysql') return preg_replace('/^select /i', 'select /*+ MAX_EXECUTION_TIME(' . self::LIMIT_MS . ') */ ', $sql, 1);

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

        return ChatbotProvider::routeLabelOf($via, $route) ?? self::VIA_LABELS[$via];
    }

    public static function pageNames(): array
    {
        return BotcakeChat::pageMap();
    }
}
