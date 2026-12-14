<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368m: the page-level tables that carry their company (host_scope; NULL = the server's own company), so two
 * companies that keep the same channel name (a shared channel, Company::sharedChannel) keep their own notes, exclusions,
 * CPP snapshots, flows and page settings for it. Every read goes through table() / scope() (Eloquent: HasPageRows) and
 * every insert adds hostColumns().
 *
 * One company on the server: no clause and no column (the SQL of before, nothing read). Before the 368m migration (the
 * column is not there yet): the rule of before, the page-name scope of 368b on the tables that had it, else no clause.
 */
final class PageRows
{
    /** table => its page column, for the rule before the migration (null: the table was read with no company clause). */
    public const TABLES = [
        'page_day_actions' => null,
        'page_day_action_logs' => null,
        'page_day_claude_actions' => null,
        'page_day_claude_action_logs' => null,
        'page_day_ceo_actions' => null,
        'page_day_ceo_action_logs' => null,
        'cpp_snapshots' => 'page_name',
        'supply_excluded_pages' => 'page_name',
        'conversation_flow_contents' => 'page_name',
        'page_settings' => null,
    ];

    /** The container key of hasHost()'s answers: table => [bool, when it was read]. */
    private const MEMO = 'page_rows.has_host';

    /** DB::table($table) kept to $co's rows (default: the current company). */
    public static function table(string $table, ?string $co = null): \Illuminate\Database\Query\Builder
    {
        return self::scope(DB::table($table), $table, $co);
    }

    /**
     * Keeps $query (on $table) to $co's rows. $column / $pageColumn: the qualified host_scope and page columns when the
     * query names them otherwise (an alias, Eloquent).
     */
    public static function scope($query, string $table, ?string $co = null, ?string $column = null, ?string $pageColumn = null)
    {
        if (Company::single()) return $query;
        $co ??= Company::current();
        if (!self::hasHost($table)) {
            $page = $pageColumn ?? self::TABLES[$table] ?? null;

            return $page === null ? $query : Company::scope($query, $page, $co);
        }

        return Company::scopeHost($query, $column ?? $table . '.host_scope', $co);
    }

    /**
     * Spec 381: the page_settings rows of $q (a PageSetting query; ordered by id) that are the current company's: its
     * pages, and its own rows of a shared channel (368m). The SQL keeps the company's page names (Company::scope) or the
     * rows stamped with its company (host_scope; NULL = the server's own company). Company::ownsPageRows then drops what a
     * NULL stamp can't tell (a page of no company, another company's page), and PageSettings::visibleRows another
     * company's rows of a shared channel. Of the "all pages" rows, the company's own stays. One company: no clause, every
     * row (as before).
     */
    public static function settings($q): \Illuminate\Support\Collection
    {
        $rows = $q->where(fn ($w) => Company::scope($w, 'page_name')->orWhere(fn ($h) => self::scope($h, 'page_settings')))
            ->orderBy('id')->get();
        if (Company::single()) return $rows;
        $key = fn (string $p) => mb_strtolower(trim($p, ' '), 'UTF-8');
        $allPage = $key(Company::allPage());
        $allPages = array_map($key, Company::allPages());
        $owns = [];

        return \App\Services\PageSettings::visibleRows($rows->filter(function ($s) use ($key, $allPage, $allPages, &$owns) {
            $pk = $key((string) $s->page_name);
            if (in_array($pk, $allPages, true)) return $pk === $allPage;

            return $owns[$pk] ??= Company::ownsPageRows((string) $s->page_name);
        }))->values();
    }

    /** The host_scope of a new row of $co (default: the current company): none with one company or before the migration. */
    public static function hostColumns(string $table, ?string $co = null): array
    {
        return Company::single() || !self::hasHost($table) ? [] : Company::hostColumns($co);
    }

    /**
     * The column is there. Read once per app (request, command, queue worker): "there" is kept for good, "not there" for
     * a minute, so a long-running worker sees the migration without a restart (spec 368l review fix 2).
     */
    public static function hasHost(string $table): bool
    {
        $app = app();
        $memo = $app->bound(self::MEMO) ? $app->make(self::MEMO) : [];
        if (isset($memo[$table]) && ($memo[$table][0] || microtime(true) - $memo[$table][1] < 60)) return $memo[$table][0];
        $has = Schema::hasTable($table) && Schema::hasColumn($table, 'host_scope');
        $memo[$table] = [$has, microtime(true)];
        $app->instance(self::MEMO, $memo);

        return $has;
    }

    /** The migration added or dropped the columns: read them again on the next call. */
    public static function forgetColumns(): void
    {
        app()->forgetInstance(self::MEMO);
    }
}
