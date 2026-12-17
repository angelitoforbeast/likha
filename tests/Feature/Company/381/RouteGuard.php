<?php

namespace Tests\Feature\Company\S381;

use App\Support\Company;
use App\Support\CompanyMove\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 381 Guard 1: decides whether one SQL statement, run for a viewer of company $co, keeps to that company.
 *
 * A statement that names a Catalog company table passes when it carries at least one company predicate whose bound
 * values are the viewer's, and none whose bound values are another company's:
 * - host_scope = / IN the viewer's token (the default company: `host_scope IS NULL` too);
 * - a page name, page key or sender column = / IN values that are all the viewer's (the default company: '' too), or
 *   NOT IN values that are all another company's (the default company's scope while one company is active);
 * - page_id = / IN the viewer's page ids;
 * - a column holding row ids (the table's primary key, or a column the Catalog maps to another table, users included)
 *   = / IN ids whose rows all belong to the viewer (looked up after the request: host_scope, page, page id, user, or the
 *   row they point at). An id with no row reads nothing and counts as the viewer's.
 * Each `?` is matched to its binding in order, so a predicate counts only with the viewer's values bound, not as text.
 */
final class RouteGuard
{
    /**
     * Catalog tables that are not one company's rows by design. Reason each.
     */
    public const SHARED = [
        'chatbot_flows' => 'the flow library is shared by every company (the owner\'s rule)',
        'chatbot_flow_versions' => 'versions of the shared flows',
        'chatbot_sequences' => 'sequences are part of the shared flow library (a flow\'s Sequence step runs them)',
        'chatbot_sequence_steps' => 'steps of the shared sequences',
        'chatblast_messages' => 'the Chatblast message library is shared (Chatblast::usersOf: messages are shared)',
        'app_settings' => 'key/value settings: the per-company keys are CompanySetting\'s (Guard 2 checks them), the rest are server settings',
        'roles' => 'role definitions: one set per server (Catalog map strategy)',
        'permissions' => 'permission definitions: one set per server (Catalog map strategy)',
        'nav_links' => 'navigation definitions: one set per server (Catalog map strategy)',
        'role_has_permissions' => 'role definitions: one set per server',
        'nav_link_role_visibility' => 'navigation definitions: one set per server',
        'br_model_capabilities' => 'boardroom model list: one set per server (Catalog map strategy)',
        'prompt_generator_settings' => 'prompt generator settings: one set per server (Catalog map strategy)',
    ];

    /** Columns holding a page name, page key or sender (compared as Company::sqlKey). */
    private const PAGE_COLS = ['page_name', 'pancake_page_name', 'page', 'page_key', 'pk', 'sender_name', 'sender', 'sender_norm', 'sender_key'];

    private array $tables = [];
    private array $fks = [];      // table => [column => target table]
    private array $pkOf = [];     // table => pk column (null: none)
    private array $pageCols = []; // table => [page columns]
    private array $owner = [];    // "table#id" => company|null

    public function __construct()
    {
        foreach (Catalog::tables() as $t => [$strategy, , $ids, $opt]) {
            if ($strategy === 'skip' || isset(self::SHARED[$t])) continue;
            $this->tables[$t] = true;
            $this->fks[$t] = $ids;
            $this->pkOf[$t] = array_key_exists('pk', $opt) ? $opt['pk'] : 'id';
            $this->pageCols[$t] = array_merge($opt['pages'] ?? [], $opt['page_ids'] ?? []);
        }
    }

    /** @return list<string> the company tables a statement names */
    public function tablesOf(string $sql): array
    {
        preg_match_all('/\b(?:from|join|into|update)\s+["`]?([a-z0-9_]+)["`]?/i', $sql, $m);
        $out = [];
        foreach ($m[1] as $t) if (isset($this->tables[strtolower($t)])) $out[strtolower($t)] = true;

        return array_keys($out);
    }

    /**
     * @return array{ok: bool, why: string} the verdict for one statement read for a viewer of $co
     */
    public function check(string $sql, array $bindings, string $co): array
    {
        $tables = $this->tablesOf($sql);
        if ($tables === []) return ['ok' => true, 'why' => 'no company table'];
        // Company::scope() for a company with no pages (whereRaw 1 = 0): the statement reads nothing.
        if (preg_match('/\b(?:where|and)\s+\(?(?:0\s*=\s*1|1\s*=\s*0)\b/i', $sql)) return ['ok' => true, 'why' => 'reads nothing'];
        // The newest id of a table alone (a cursor start, as the live feed's): no row, no company data.
        if (preg_match('/^\s*select\s+(?:max|min)\(["`]?id["`]?\)\s+as\s+aggregate\s+from\s+["`]?\w+["`]?\s*$/i', $sql)) return ['ok' => true, 'why' => 'an id position'];
        // An id range bound for a later scoped read (MIN(id), MAX(id) over a date range): ids only, no company data.
        if (preg_match('/^\s*select\s+MIN\((?:\w+\.)?id\)\s+AS\s+lo\s*,\s*MAX\((?:\w+\.)?id\)\s+AS\s+hi\s+from\s/i', $sql)) return ['ok' => true, 'why' => 'an id range'];
        // A plain insert (VALUES, no SELECT) is stamped for the viewer: host_scope bound to the viewer's token, or, for the
        // default company, no host_scope column (NULL = the server's own company, Company::hostColumns()).
        if (preg_match('/^\s*insert\s+into\s+["`]?\w+["`]?\s*\(([^)]*)\)\s*values\s*\(/i', $sql, $m) && !preg_match('/\bselect\b/i', $sql)) {
            $cols = array_map(fn ($c) => trim($c, " \"`"), explode(',', $m[1]));
            $at = array_search('host_scope', $cols, true);
            if ($at === false) return Company::isDefault($co) ? ['ok' => true, 'why' => ''] : ['ok' => false, 'why' => 'insert without the viewer\'s host_scope'];
            $rows = intdiv(count($bindings), max(1, count($cols)));
            for ($r = 0; $r < $rows; $r++) {
                if ((string) ($bindings[$r * count($cols) + $at] ?? '') !== (string) (Company::hostValue($co) ?? '')) return ['ok' => false, 'why' => 'insert stamped for another company'];
            }

            return ['ok' => true, 'why' => ''];
        }
        $viewer = false;
        $foreign = [];
        foreach ($this->predicates($sql, $bindings) as [$col, $op, $values, $qualifier]) {
            $v = $this->classify($col, $op, $values, $qualifier, $tables, $co);
            if ($v === 'viewer') $viewer = true;
            if ($v === 'foreign') $foreign[] = "{$col} {$op} " . json_encode($values);
        }
        if (Company::isDefault($co) && preg_match('/\bhost_scope["`]?\s+is\s+null/i', $sql)) $viewer = true;
        if ($foreign) return ['ok' => false, 'why' => 'another company\'s values: ' . implode('; ', $foreign)];
        if (!$viewer) return ['ok' => false, 'why' => 'no company predicate on ' . implode(', ', $tables)];

        return ['ok' => true, 'why' => ''];
    }

    /**
     * Every predicate with a `?` (or a quoted literal) on its right: [column, op, values, table qualifier].
     * @return list<array{0: string, 1: string, 2: list<mixed>, 3: ?string}>
     */
    private function predicates(string $sql, array $bindings): array
    {
        $out = [];
        $k = 0;
        $len = strlen($sql);
        $cur = null; // the predicate whose IN list is being read
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            if ($c === "'") { // skip a string literal ('' escapes)
                $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === "'" && ($sql[$j + 1] ?? '') === "'") { $j += 2; continue; }
                    if ($sql[$j] === "'") break;
                    $j++;
                }
                $lit = substr($sql, $i + 1, $j - $i - 1);
                if ($p = $this->leftOf(substr($sql, 0, $i))) $out[] = [$p[0], $p[1], [str_replace("''", "'", $lit)], $p[2]];
                $i = $j;
                continue;
            }
            if ($c !== '?') continue;
            $value = $bindings[$k++] ?? null;
            $prefix = substr($sql, 0, $i);
            if (preg_match('/\?\s*,\s*$/', $prefix)) { // the next value of an IN list
                if ($cur !== null) $out[$cur][2][] = $value;
                continue;
            }
            $cur = null;
            if ($p = $this->leftOf($prefix)) { $out[] = [$p[0], $p[1], [$value], $p[2]]; $cur = count($out) - 1; }
        }
        // Ids written into the SQL (whereIntegerInRaw: Eloquent eager loads): "col" in (1, 2).
        preg_match_all('/(?:["`]?(\w+)["`]?\.)?["`]?(\w+)["`]?\s+in\s*\(\s*(\d+(?:\s*,\s*\d+)*)\s*\)/i', $sql, $mm, PREG_SET_ORDER);
        foreach ($mm as $m) $out[] = [strtolower($m[2]), 'in', array_map('intval', preg_split('/\s*,\s*/', $m[3])), $m[1] !== '' ? strtolower($m[1]) : null];

        return $out;
    }

    /** The column and operator right before a value: [column (lower case), op, table qualifier], or null. */
    private function leftOf(string $prefix): ?array
    {
        // A run's company kept in its JSON state (sync_state.company): a company token, as host_scope.
        if (preg_match('/json_extract\(\s*["`]?\w+["`]?\s*,\s*\'\$\."?company"?\'\s*\)\s*(=|in\s*\()\s*$/i', $prefix, $j)) {
            return ['host_scope', strtolower(rtrim($j[1], " (")), null];
        }
        $col = '(?:["`]?(\w+)["`]?\.)?["`]?(\w+)["`]?';
        $re = '/(?:' . $col . '|LOWER\(\s*B?TRIM\(\s*(?:COALESCE\(\s*)?' . $col . '\s*(?:,\s*\'\'\s*\))?\s*\)\s*\))\s*(=|!=|<>|not\s+in\s*\(|in\s*\()\s*$/i';
        if (!preg_match($re, $prefix, $m)) return null;
        $name = $m[2] !== '' ? $m[2] : ($m[4] ?? '');
        $qual = $m[2] !== '' ? ($m[1] ?: null) : (($m[3] ?? '') ?: null);
        $op = strtolower(preg_replace('/\s+/', ' ', rtrim($m[5], " (")));

        return [strtolower($name), $op, $qual !== null ? strtolower($qual) : null];
    }

    /** 'viewer', 'foreign' or null (not a company predicate). */
    private function classify(string $col, string $op, array $values, ?string $qual, array $tables, string $co): ?string
    {
        $values = array_values(array_filter($values, fn ($v) => $v !== null));
        if ($values === []) return null;
        // 'viewer': every value is the viewer's; 'foreign': every value is another company's; a mixed list (every page)
        // keeps no company by itself: null.
        $neg = in_array($op, ['not in', '!=', '<>'], true);
        $default = Company::isDefault($co);
        $other = array_values(array_diff(array_keys(Company::companies()), [$co]));
        $within = fn (array $set, array $of) => $set !== [] && array_diff($set, $of) === [];
        // Spec 419: org_change_logs names its company in `company` (the slug), as host_scope does.
        if ($col === 'host_scope' || ($col === 'company' && in_array('org_change_logs', $tables, true))) {
            $set = array_map(fn ($v) => strtolower(trim((string) $v)), $values);
            if ($neg) return $default && $within($set, $other) ? 'viewer' : null;
            // '*': a row every company shares on purpose (the fee settings' fallback), next to the viewer's own.
            if ($within($set, [$co, '*'])) return 'viewer';

            return $within($set, $other) ? 'foreign' : null;
        }
        if (in_array($col, self::PAGE_COLS, true)) {
            $senders = str_starts_with($col, 'sender');
            $mine = $this->pageKeys($co, $senders);
            $theirs = [];
            foreach ($other as $o) $theirs = array_merge($theirs, $this->pageKeys($o, $senders));
            $theirs = array_values(array_diff($theirs, $mine));
            $set = array_map(fn ($v) => Company::sqlKey((string) $v), $values);
            if ($neg) return $default && $within($set, $theirs) ? 'viewer' : null;
            if ($within($set, $default ? [...$mine, ''] : $mine)) return 'viewer';

            return $within($set, $theirs) ? 'foreign' : null;
        }
        if ($col === 'page_id') {
            $set = array_map(fn ($v) => trim((string) $v), $values);
            $theirs = array_map('strval', Company::foreignPageIds($co));
            if ($neg) return $default && $within($set, $theirs) ? 'viewer' : null;
            if ($within($set, array_map('strval', Company::pageIds($co)))) return 'viewer';

            return $within($set, $theirs) ? 'foreign' : null;
        }
        // Row ids: the primary key of a table of the statement, or a column the Catalog maps to another table.
        $target = $this->targetOf($col, $qual, $tables);
        if ($target === null) return $neg ? null : $this->byNaturalKey($col, $qual, $values, $tables, $co, $other);
        $owners = array_values(array_filter(array_map(fn ($id) => $this->ownerOf($target, $id), $values), fn ($o) => $o !== 'none'));
        // The default company's user scope: every row but the other companies' users' (Company::otherUsers).
        if ($neg) return $default && $target === 'users' && $within($owners, $other) ? 'viewer' : null;
        if ($owners === [] || $within($owners, [$co])) return 'viewer';

        return $within($owners, $other) ? 'foreign' : null;
    }

    /** Natural keys a screen reads by after a scoped read (an ad's id, a waybill): checked like ids, on the rows they pick. */
    private const NATURAL_KEYS = ['ad_id', 'adset_id', 'campaign_id', 'account_id', 'waybill', 'waybill_number'];

    /**
     * 'viewer' when every row of the statement's table that the natural key picks is the viewer's, 'foreign' when every
     * one is another company's, else null (not a natural key, no table to read, or mixed).
     */
    private function byNaturalKey(string $col, ?string $qual, array $values, array $tables, string $co, array $other): ?string
    {
        if (!in_array($col, self::NATURAL_KEYS, true)) return null;
        $table = $qual !== null && isset($this->tables[$qual]) ? $qual : (count($tables) === 1 ? $tables[0] : null);
        if ($table === null || ($this->pkOf[$table] ?? null) === null || !Schema::hasColumn($table, $col)) return null;
        $pk = $this->pkOf[$table];
        $owners = [];
        foreach (DB::table($table)->whereIn($col, array_slice($values, 0, 200))->limit(200)->pluck($pk) as $id) $owners[] = $this->ownerOf($table, $id);
        $owners = array_values(array_filter($owners, fn ($o) => $o !== 'none'));
        if ($owners === [] || array_diff($owners, [$co]) === []) return 'viewer';

        return array_diff($owners, $other) === [] ? 'foreign' : null;
    }

    /** The table whose rows a column = ? picks: [table of the pk] or [the Catalog target of the column]. */
    private function targetOf(string $col, ?string $qual, array $tables): ?string
    {
        $cands = $qual !== null && isset($this->tables[$qual]) ? [$qual] : $tables;
        foreach ($cands as $t) {
            if (($this->pkOf[$t] ?? null) === $col) return $t;
            if (isset($this->fks[$t][$col]) && (isset($this->tables[$this->fks[$t][$col]]) || $this->fks[$t][$col] === 'users')) return $this->fks[$t][$col];
        }
        if ($col === 'user_id' || $col === 'created_by') return 'users';

        return null;
    }

    /** The company of row $id of $table: a company, 'none' (no such row) or 'unknown'. */
    public function ownerOf(string $table, mixed $id): string
    {
        $key = $table . '#' . $id;
        if (isset($this->owner[$key])) return $this->owner[$key];
        $this->owner[$key] = 'unknown'; // a cycle reads as unknown
        if ($table === 'users') return $this->owner[$key] = Company::ofUser((int) $id);
        $pk = $this->pkOf[$table] ?? 'id';
        if ($pk === null || !Schema::hasTable($table)) return $this->owner[$key];
        $row = DB::table($table)->where($pk, $id)->first();
        if ($row === null) return $this->owner[$key] = 'none';
        $row = (array) $row;
        if (array_key_exists('host_scope', $row)) return $this->owner[$key] = ($row['host_scope'] ?: Company::default());
        foreach ($this->pageCols[$table] ?? [] as $c) {
            if (!array_key_exists($c, $row) || $row[$c] === null || $row[$c] === '') continue;
            $o = $c === 'page_id' ? Company::ofPageId((string) $row[$c]) : Company::ofPage((string) $row[$c]);
            if ($o !== null) return $this->owner[$key] = $o;
        }
        foreach ($this->fks[$table] ?? [] as $c => $target) {
            if (($row[$c] ?? null) === null) continue;
            $o = $this->ownerOf($target, $row[$c]);
            if ($o !== 'unknown' && $o !== 'none') return $this->owner[$key] = $o;
        }

        return $this->owner[$key];
    }

    /** @return list<string> the keys scope() compares for $co: page names (and the "all pages" page) or senders */
    private function pageKeys(string $co, bool $senders): array
    {
        if ($senders) return Company::senders($co);
        $out = [Company::sqlKey(Company::allPage($co))];
        foreach (Company::pages($co) as $p) $out[] = Company::sqlKey($p);

        return $out;
    }
}
