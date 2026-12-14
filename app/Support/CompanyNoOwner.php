<?php

namespace App\Support;

use App\Listeners\RefuseRememberedLoginUnlessCeo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c D9: the rows with no owner, for the owner's "No company" screen. A Pancake conversation whose page id has no
 * page mapping (or whose page has no company row), and a J&T row whose sender has no sender mapping (spec 368e: a
 * mapping always has a company, its host_scope or the server's). With two or more active companies these rows are hidden from every company's staff (Company::scope);
 * the owner links each page id or sender to a page so they belong to a company again.
 *
 * Bounded: each list reads only the newest ROWS rows of its table (an id range, from MAX(id)), with a 15-second statement
 * cap on MySQL, and shows at most LIMIT entries.
 */
final class CompanyNoOwner
{
    public const ROWS = 200000;
    public const LIMIT = 500;
    private const CAP_MS = 15000;

    /**
     * Spec 379: the app_settings row naming the single platform owner (the owner of every company on the server) by user
     * id. Unset: no one reaches another company's people on /owner/users, /accounts or /assign-roles.
     */
    public const PLATFORM_OWNER_KEY = 'platform.owner_user_id';

    /** The owner: a CEO of the server's own company (the other companies' staff never see rows with no owner). */
    public static function isOwner(mixed $user): bool
    {
        return $user !== null && Company::ofUser($user) === Company::default() && RefuseRememberedLoginUnlessCeo::isCeo($user);
    }

    /**
     * Spec 379: the one account that may reset, create and change the role of another company's people: the owner (above),
     * active, and named by the PLATFORM_OWNER_KEY row. Every other CEO, Admin and Marketing - OIC is bound to their own
     * company. Read only where another company could be reached (two or more companies), so one company reads nothing.
     */
    public static function isPlatformOwner(mixed $user): bool
    {
        if (!is_object($user) || !self::isOwner($user)) return false;
        if (mb_strtolower(trim((string) ($user->employeeProfile?->status ?? ''))) === 'inactive') return false;
        $id = (int) (DB::table('app_settings')->where('key', self::PLATFORM_OWNER_KEY)->value('value') ?? 0);

        return $id > 0 && $id === (int) $user->id;
    }

    /**
     * @return list<array{page_id: string, page: ?string, why: string, rows: int, last_seen: ?string}> the Pancake page ids
     *   with no company, most rows first
     */
    public static function pancakePageIds(): array
    {
        if (!Schema::hasTable('pancake_conversations')) return [];
        $min = self::lowestId('pancake_conversations');
        $rows = self::select('select pancake_page_id as k, COUNT(*) as n, MAX(updated_at) as last_seen from pancake_conversations'
            . ' where id >= ? and pancake_page_id is not null group by pancake_page_id', [$min]);
        $pages = Schema::hasTable('pancake_id') ? DB::table('pancake_id')->pluck('pancake_page_name', 'pancake_page_id')->all() : [];
        $out = [];
        foreach ($rows as $r) {
            $id = trim((string) $r->k);
            if ($id === '') continue;
            $page = $pages[$id] ?? null;
            if ($page !== null && Company::tagOf((string) $page) !== null) continue;
            $out[] = ['page_id' => $id, 'page' => $page, 'why' => $page === null ? 'No page mapping' : 'The page has no company',
                'rows' => (int) $r->n, 'last_seen' => $r->last_seen !== null ? (string) $r->last_seen : null];
        }

        return self::top($out);
    }

    /**
     * @return list<array{sender: string, page: ?string, why: string, rows: int, last_seen: ?string}> the J&T senders with
     *   no company, most rows first
     */
    public static function jntSenders(): array
    {
        if (!Schema::hasTable('from_jnts')) return [];
        $min = self::lowestId('from_jnts');
        $rows = self::select("select LOWER(TRIM(COALESCE(sender,''))) as k, MIN(sender) as sender, COUNT(*) as n, MAX(created_at) as last_seen"
            . " from from_jnts where id >= ? group by LOWER(TRIM(COALESCE(sender,'')))", [$min]);
        // Spec 368e merge (E1 open question 2): a mapped sender has a company (its mapping's host_scope; no stamp = the
        // server's own, spec 368e item 4), so only the senders with no mapping are listed.
        $mapped = [];
        if (Schema::hasTable('page_sender_mappings')) {
            foreach (DB::table('page_sender_mappings')->get(['PAGE', 'SENDER_NAME']) as $m) {
                $k = Company::sqlKey($m->SENDER_NAME);
                if ($k !== '') $mapped[$k] = true;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $k = (string) $r->k;
            if ($k === '') continue; // no sender: the default company's (spec 368c #1)
            if (isset($mapped[$k])) continue;
            $out[] = ['sender' => trim((string) $r->sender), 'page' => null, 'why' => 'No sender mapping',
                'rows' => (int) $r->n, 'last_seen' => $r->last_seen !== null ? (string) $r->last_seen : null];
        }

        return self::top($out);
    }

    private static function lowestId(string $table): int
    {
        return max(0, (int) DB::table($table)->max('id') - self::ROWS + 1);
    }

    private static function top(array $out): array
    {
        usort($out, fn ($a, $b) => [$b['rows'], (string) $b['last_seen']] <=> [$a['rows'], (string) $a['last_seen']]);

        return array_slice($out, 0, self::LIMIT);
    }

    /** A SELECT with the statement cap of this database (MySQL hint, MariaDB SET STATEMENT); others as written. */
    private static function select(string $sql, array $bindings): array
    {
        $driver = DB::getDriverName();
        if ($driver === 'mariadb') {
            $sql = 'SET STATEMENT max_statement_time=' . (self::CAP_MS / 1000) . ' FOR ' . $sql;
        } elseif ($driver === 'mysql') {
            $sql = preg_replace('/^select /i', 'select /*+ MAX_EXECUTION_TIME(' . self::CAP_MS . ') */ ', $sql, 1);
        }

        return DB::select($sql, $bindings);
    }
}
