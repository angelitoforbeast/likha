<?php

namespace App\Support\CompanyMove;

use App\Support\Company;

/**
 * Spec 372 S-372.A: `--plan` reads both databases and writes nothing. It lists per table the phase, the rows, the
 * target's highest id and the new AUTO_INCREMENT, and refuses (blockers) on anything the copy would trip over.
 */
class Planner
{
    public function __construct(private Context $ctx)
    {
    }

    /**
     * $scope (a phase run, CompanyMove::scope): only these tables get the per-table source scans (drop_empty values,
     * encrypted values, page ids), and the left-out counts (notes only) are not read. --plan itself passes none: all.
     *
     * @param array<int, string>|null $scope
     * @return array{tables: array<int, array<string, mixed>>, blockers: array<int, string>, notes: array<int, string>, token: string}
     */
    public function plan(int $days = 60, ?array $scope = null): array
    {
        $in = fn (string $table) => $scope === null || in_array($table, $scope, true);
        $ctx = $this->ctx;
        $blockers = $notes = [];
        if ($ctx->sameDatabase()) $blockers[] = 'source and target are the same database';
        $cutoff = now()->subDays($days)->toDateTimeString();

        $rows = [];
        $tops = [];
        $columns = [];
        foreach (Catalog::tables() as $table => [$strategy]) {
            if ($strategy === 'skip') continue;
            $pk = Catalog::pk($table);
            $columns[$table] = collect($ctx->target()->getSchemaBuilder()->getColumns($table))->keyBy('name')->all();
            $srcCols = collect($ctx->source()->getSchemaBuilder()->getColumns($table))->pluck('name')->all();
            $missing = array_diff($srcCols, array_keys($columns[$table]));
            // columns only the source has that no code reads (Catalog drop_empty): left out while every value is NULL
            $drop = array_values(array_intersect($missing, Catalog::get($table)[3]['drop_empty'] ?? []));
            $missing = array_diff($missing, $drop);
            if ($missing !== []) $blockers[] = "$table: the target has no column " . implode(', ', $missing) . ' (migrate the target first)';
            if ($drop !== [] && $in($table)) {
                $n = $this->nonNull($table, $drop);
                if ($n > 0) $blockers[] = "$table: $n source row(s) have a value in " . implode(', ', $drop) . ', which the target does not have and no code reads (decide: drop the values or add the columns)';
                else $notes[] = "$table: " . implode(', ', $drop) . ' are only in the source and empty there: left out';
            }
            if ($pk === null) {
                $rows[] = ['table' => $table, 'phase' => Phases::of($table), 'strategy' => $strategy, 'rows' => $this->estimate($table), 'recent' => null,
                    'target_max' => null, 'auto_increment' => null, 'status' => 'pivot'];
                continue;
            }
            $tops[$table] = Reservation::top($ctx, $table);
        }
        foreach (Catalog::tables() as $table => [$strategy, , $ids]) {
            if ($strategy === 'skip' || ($pk = Catalog::pk($table)) === null) continue;
            $top = $tops[$table];
            $tmax = $ctx->ownMax($table);
            $status = 'ok';
            // macro_output_pages is written with the orders (OrderRows): its range is free until macro_output started
            if ($ctx->progress($table === OrderRows::TABLE ? 'macro_output' : $table) === null) {
                $inRange = $ctx->target()->table($table)->whereBetween($pk, [$ctx->offset + 1, $top])->count();
                if ($inRange > 0) $blockers[] = $status = "$table: the target already has $inRange ids in " . ($ctx->offset + 1) . "..$top (offset collision)";
                $seq = Reservation::sequence($ctx->target(), $table);
                if ($pk === 'id' && $seq >= $ctx->offset + 1) {
                    $blockers[] = $status = "$table: the target's AUTO_INCREMENT ($seq) is already past the offset; pick another --offset";
                }
            }
            $limit = Reservation::limit($columns[$table][$pk] ?? []);
            if ($limit !== null && $top + 1 > $limit) $blockers[] = $status = "$table.$pk is " . ($columns[$table][$pk]['type'] ?? '?') . ": " . ($top + 1) . ' would overflow it';
            foreach ($ids as $col => $ref) {
                if (!isset($columns[$table][$col]) || !isset($tops[$ref])) continue;
                $l = Reservation::limit($columns[$table][$col]);
                if ($l !== null && $tops[$ref] > $l) $blockers[] = $status = "$table.$col is " . ($columns[$table][$col]['type'] ?? '?') . ": moved $ref ids up to {$tops[$ref]} would overflow it";
            }
            $recent = null;
            if (isset(Phases::RECENT[$table]['since'])) {
                $first = Phases::firstIdSince($ctx->source(), $table, Phases::RECENT[$table]['since'], $cutoff, $pk);
                $recent = $first === null ? 0 : '~' . max(0, (int) $ctx->source()->table($table)->max($pk) - $first + 1);
            } elseif (isset(Phases::RECENT[$table])) {
                $recent = isset(Phases::RECENT[$table]['all']) ? 'all' : 'scan';
            }
            $rows[] = ['table' => $table, 'phase' => Phases::of($table), 'strategy' => $strategy, 'rows' => $this->estimate($table), 'recent' => $recent,
                'target_max' => $tmax, 'auto_increment' => $pk === 'id' ? $top + 1 : null, 'status' => $status];
        }

        // encrypted values need the source key (spec 371 delivers it); values an older key encrypted are counted
        $keyProblem = SourceAppKey::problem($ctx->co);
        $columns = [['app_settings', 'value']];
        foreach (Catalog::tables() as $table => [$strategy, , , $o]) {
            if ($strategy !== 'skip') foreach ($o['enc'] ?? [] as $col) $columns[] = [$table, $col];
        }
        foreach ($columns as [$table, $col]) {
            if (!$in($table)) continue;
            [$encrypted, $bad] = $this->encryptedCounts($table, $col, $keyProblem === null);
            if ($encrypted === 0) continue;
            if ($keyProblem !== null && $ctx->holdEncrypted) {
                $notes[] = "$table.$col: $encrypted encrypted value(s) held (no source key, rehearsal): "
                    . ($table === 'app_settings' ? 'those settings are not written' : 'written as NULL, or empty where the column takes no NULL');
            } elseif ($keyProblem !== null) {
                $blockers[] = "$table.$col holds $encrypted encrypted values and " . $keyProblem;
            } elseif ($bad > 0) {
                $line = "$table.$col: $bad of $encrypted encrypted values do not decrypt with the source key (an older key?)";
                if ($ctx->skipUndecryptable) $notes[] = $line . '; --skip-undecryptable copies them unchanged';
                else $blockers[] = $line . '; give --skip-undecryptable to copy them unchanged';
            }
        }

        $settings = (new Specials($ctx, new Copier($ctx)))->settingsPlan();
        array_push($blockers, ...$settings['blockers']);
        array_push($notes, ...$settings['notes']);

        $emails = $ctx->source()->table('users')->pluck('email')->map(fn ($e) => mb_strtolower(trim((string) $e)))->all();
        foreach (array_chunk($emails, 500) as $chunk) {
            foreach ($ctx->own('users')->whereIn('email', $chunk)->pluck('email') as $e) $blockers[] = "users: $e is on both servers (rename it on one side first)";
        }
        $ids = Specials::pageIdScan($ctx, $scope);
        foreach ($ids['unmapped'] as $id => $where) {
            $blockers[] = "page id $id is used in " . implode(', ', array_unique($where)) . ' but has no botcake/page_id row in the source'
                . (\App\Services\BotcakeMock::isTestId((string) $id) ? ' (a 99... test page id: botcake:stress-page)' : '');
        }
        // owner's ruling (2026-12-13): the stress-test pages' rows are never moved
        [$sa, $sb] = config('company_move.stress_page_ids');
        foreach ($ids['stress'] as $where => $n) $notes[] = "$where: $n row(s) left out (stress test, page ids $sa to $sb)";
        // Owner's ruling (2026-12-13): a channel name of both companies stays shared (each order's company row decides);
        // any other name both use still refuses (SharedChannels).
        // 372w: the shared and assigned page checks below guard setup's decisions. Once the company is active, setup and
        // recent refuse (372l M1) and its new orders are made here with its company row, so they only note what they find.
        $late = Company::isActive($ctx->co);
        $page = function (string $line) use (&$blockers, &$notes, $late): void {
            if ($late) $notes[] = 'after activation, not a blocker: ' . $line;
            else $blockers[] = $line;
        };
        $shared = SharedChannels::scan($ctx);
        $srcIds = $shared['both'] === [] ? [] : $this->botcakePageIds($ctx->source());
        $tgtIds = $shared['both'] === [] ? [] : $this->botcakePageIds($ctx->target());
        foreach ($shared['both'] as $k => $e) {
            if ($e['channel']) continue;
            $why = $e['source_channel'] ? " (a channel of {$ctx->co} but not in " . Company::default() . "'s channel list)"
                : ($e['target_channel'] ? " (a channel of " . Company::default() . " but not in {$ctx->co}'s channel list)" : '');
            $why .= $this->pageIdText($srcIds[$k] ?? null, $tgtIds[$k] ?? null);
            $page($e['theirs'] !== null ? "page {$e['name']} belongs to {$e['theirs']} on the target$why"
                : "page {$e['name']} already has rows of the target's own company$why");
        }
        $reserved = Company::pageKey(\App\Services\MetaAds\HourlySpend::UNKNOWN_PAGE);
        $channels = array_diff_key($shared['channels'], [$reserved => true]);
        if ($channels !== []) {
            $notes[] = 'shared channel names (both companies keep them; no page company row is written, each order keeps its company row): '
                . implode(', ', $channels);
        }
        if (isset($shared['channels'][$reserved])) {
            $notes[] = 'page ' . $shared['channels'][$reserved] . ": the ad spend with no page, written only by the server's own company (368b): "
                . "{$ctx->co}'s rows under it are left out, no page company row (owner's ruling 2026-12-13)";
        }
        // owner's ruling (2026-12-13): names assigned to the moving company (database/company_move/pages.php)
        foreach ($shared['assigned'] as $e) {
            $o = AssignedPages::targetOrders($ctx, $e['name']);
            $stay = count($o['own']) + count($o['none']);
            $line = "page {$e['name']}: assigned to {$ctx->co} (database/company_move/pages.php); the target's $stay order(s) under it stay "
                . Company::default() . "'s (" . count($o['none']) . ' get their company row in setup)'
                . ($e['theirs'] !== null && $e['theirs'] !== $ctx->co ? "; setup sets its company row from {$e['theirs']} to {$ctx->co}" : '');
            $notes[] = $line;
            if ($e['theirs'] !== null && !in_array($e['theirs'], [$ctx->co, Company::default()], true)) {
                $page("page {$e['name']} is assigned to {$ctx->co} but belongs to {$e['theirs']} on the target");
            }
            if ($o['other'] !== []) {
                $page("page {$e['name']} is assigned to {$ctx->co} but " . count($o['other']) . " of the target's own orders under it have another company's row");
            }
            if ($e['tables'] !== []) {
                $page("page {$e['name']} is assigned to {$ctx->co} but the target uses it in " . implode(', ', $e['tables']) . ' too (decide those rows first)');
            }
        }
        if ($scope === null) array_push($notes, ...$this->leftOut());
        foreach (Catalog::tables() as $table => [$strategy, , , $o]) {
            if ($strategy === 'skip' || empty($o['report_unmoved']) || !$in($table)) continue;
            if (($line = self::unmovedLine($this->ctx, $table)) !== null) $notes[] = $line;
        }
        foreach ($this->uniqueRefusals() as $b) $blockers[] = $b;
        if (($ips = $this->allowedIps()) !== null) $notes[] = $ips;

        return ['tables' => $rows, 'blockers' => array_values(array_unique($blockers)), 'notes' => array_values(array_unique($notes)), 'token' => $this->token()];
    }

    /**
     * Catalog report_unmoved (br_credentials; owner, 2026-12-14: the boardroom stays global for the move): the source rows
     * whose keep_moved column points at a row the target shares (Maps: same natural key and content) are left out, the
     * target's row serves both companies. Ids of the shared rows => source rows under each.
     *
     * @return array<int, int>
     */
    public static function unmoved(Context $ctx, string $table): array
    {
        [, , $ids, $o] = Catalog::get($table);
        if (!isset($o['keep_moved'])) return [];
        $col = $o['keep_moved'];
        $shared = [];
        foreach ($ctx->source()->table($table)->orderBy(Catalog::pk($table) ?? 'id')->pluck($col) as $v) {
            if ($v !== null && !Maps::copied($ids[$col], $ctx, (int) $v)) $shared[(int) $v] = ($shared[(int) $v] ?? 0) + 1;
        }

        return $shared;
    }

    /**
     * "br_credentials: 4 left out (agent shared with incepxion)"; a row pointing at no source row at all is an orphan:
     * "br_credentials: 1 left out (orphan agent_id: no such br_agents row)". null when none is left out.
     */
    public static function unmovedLine(Context $ctx, string $table): ?string
    {
        $unmoved = self::unmoved($ctx, $table);
        if ($unmoved === []) return null;
        [, , $ids, $o] = Catalog::get($table);
        $col = $o['keep_moved'];
        $ref = $ids[$col];
        $exists = collect();
        foreach (array_chunk(array_keys($unmoved), Copier::IN_CHUNK) as $chunk) { // 372p: IN lists of at most 1,000 ids
            $exists = $exists->union($ctx->source()->table($ref)->whereIn('id', $chunk)->pluck('id')->map(fn ($v) => (int) $v)->flip());
        }
        $shared = $orphan = 0;
        foreach ($unmoved as $id => $n) $exists->has($id) ? $shared += $n : $orphan += $n;
        $what = $ref === 'br_agents' ? 'agent' : $ref . ' row';
        $parts = [];
        if ($shared > 0) $parts[] = "$shared left out ($what shared with " . Company::default() . ')';
        if ($orphan > 0) $parts[] = "$orphan left out (orphan $col: no such $ref row)";

        return "$table: " . implode(', ', $parts);
    }

    /** Unique keys that still hold one value per server instead of per company (the copy would collide). */
    private function uniqueRefusals(): array
    {
        $out = [];
        foreach (['chatblast_campaigns' => ['kind'], 'night_run_steps' => ['night_date', 'kind']] as $table => $cols) {
            foreach ($this->ctx->target()->getSchemaBuilder()->getIndexes($table) as $ix) {
                if (!empty($ix['unique']) && $ix['columns'] === $cols) {
                    $out[] = "$table has a unique key on (" . implode(', ', $cols) . ') without the company'
                        . ($table === 'chatblast_campaigns' ? ' (migrate the target: 368210)' : ' (migrate the target: 372100)');
                }
            }
        }

        return $out;
    }

    /**
     * The source rows the move leaves out, per table (owner's rulings Q5 and channel names, 2026-12-13): skip_on (the
     * target already holds the value, e.g. a waybill: the target's row stays) and shared_pages (a shared channel name:
     * the target's page-level rows stay). Read in primary key ranges of CHUNK rows, the target by those values only.
     *
     * @return array<int, string>
     */
    private function leftOut(): array
    {
        $ctx = $this->ctx;
        $channels = SharedChannels::names($ctx);
        $out = [];
        foreach (Catalog::tables() as $table => [$strategy, , , $o]) {
            if ($strategy === 'skip' || (empty($o['skip_on']) && empty($o['shared_pages']))) continue;
            $pk = Catalog::pk($table) ?? 'id';
            $shared = [];
            foreach ($channels === [] ? [] : $o['shared_pages'] ?? [] as $col) $shared[$col] = 0;
            $taken = array_fill_keys($o['skip_on'] ?? [], 0);
            if ($shared === [] && $taken === []) continue;
            $hasScope = $ctx->hasColumn($table, 'host_scope');
            $src = $ctx->source();
            $max = (int) $src->table($table)->max($pk);
            $min = (int) $src->table($table)->min($pk);
            $read = fn (int $lo, int $hi) => $src->table($table)->whereBetween($pk, [$lo, $hi])->get()->map(fn ($r) => (array) $r)->all();
            Windows::walk($table, $pk, $min, $max, self::CHUNK, $read, function (array $rows) use ($ctx, $table, $hasScope, $channels, &$shared, &$taken) {
                // another company's row in the source is not moved at all (Mapper)
                if ($hasScope) $rows = array_filter($rows, fn ($r) => in_array((string) ($r['host_scope'] ?? ''), ['', $ctx->co], true));
                foreach ($shared as $col => $_) {
                    $before = count($rows);
                    $rows = array_filter($rows, fn ($r) => !isset($channels[Company::pageKey((string) ($r[$col] ?? ''))]));
                    $shared[$col] += $before - count($rows);
                }
                foreach ($taken as $col => $_) {
                    $values = array_values(array_unique(array_filter(array_map(fn ($r) => $r[$col] ?? null, $rows), fn ($v) => $v !== null && $v !== '')));
                    if ($values === []) continue;
                    $held = [];
                    foreach (array_chunk($values, 500) as $chunk) {
                        foreach ($ctx->own($table)->whereIn($col, $chunk)->pluck($col) as $v) $held[mb_strtolower((string) $v)] = true;
                    }
                    $before = count($rows);
                    $rows = array_filter($rows, fn ($r) => !isset($held[mb_strtolower((string) ($r[$col] ?? ''))]));
                    $taken[$col] += $before - count($rows);
                }
            });
            foreach ($taken as $col => $n) {
                $out[] = "$table: $n row(s) left out, the target already holds their $col (the target's row stays" . ($hasScope ? ', as ' . Company::default() . "'s" : '') . ')';
            }
            foreach ($shared as $col => $n) {
                if ($n > 0) $out[] = "$table: $n row(s) left out on shared channel names ($col; the target's rows for those names stay)";
            }
        }

        return $out;
    }

    /** The id windows leftOut() and encryptedCounts() start with (Windows makes them smaller after a 3024). */
    private const CHUNK = 5000;

    private const ENC_WINDOW = 50000;

    /**
     * allowed_ips is never written by the tool (owner's rule; spec 368e-1 made it per company): the moved company's IPs that
     * the target does not list for it yet, for the owner to add by hand on the allowed-IP screen as that company.
     */
    private function allowedIps(): ?string
    {
        $co = $this->ctx->co;
        $src = $this->ctx->source()->table('allowed_ips');
        if ($this->ctx->source()->getSchemaBuilder()->hasColumn('allowed_ips', 'host_scope')) {
            $src->where(fn ($q) => $q->whereNull('host_scope')->orWhere('host_scope', '')->orWhere('host_scope', $co));
        }
        $ips = $src->orderBy('id')->pluck('ip_address')->map(fn ($v) => trim((string) $v))->filter()->unique()->values()->all();
        if ($ips === []) return null;
        $have = $this->ctx->target()->table('allowed_ips')->where('host_scope', $co)->pluck('ip_address')->map(fn ($v) => trim((string) $v))->all();
        $add = array_values(array_diff($ips, $have));
        if ($add === []) return null;

        return 'allowed_ips: not moved (owner adds them by hand as ' . $co . '): ' . count($add) . ' IP(s): ' . implode(', ', $add);
    }

    /**
     * page key => ['id' => the botcake page id, 'active' => bool] of a database: the active row first, else the newest
     * inactive one (page_settings is small).
     *
     * @return array<string, array{id: string, active: bool}>
     */
    private function botcakePageIds(\Illuminate\Database\Connection $db): array
    {
        $out = [];
        foreach ($db->table('page_settings')->where('provider', 'botcake')->where('key', 'page_id')->orderByDesc('active')->orderByDesc('id')
            ->get(['page_name', 'value', 'active']) as $r) {
            $out[Company::pageKey($r->page_name)] ??= ['id' => trim((string) $r->value), 'active' => (bool) $r->active];
        }

        return $out;
    }

    /** What a colliding page name is on each side, for the owner's decision per name. */
    private function pageIdText(?array $src, ?array $tgt): string
    {
        $side = fn (?array $x, string $co) => $x === null ? "$co has no Facebook page id for it"
            : "$co page id {$x['id']}" . ($x['active'] ? '' : ' (inactive)');
        if ($src !== null && $tgt !== null && $src['id'] === $tgt['id']) {
            return "; the same Facebook page on both (page id {$src['id']}" . ($src['active'] ? '' : ', inactive on ' . $this->ctx->co) . ')';
        }

        return '; ' . $side($src, $this->ctx->co) . ', ' . $side($tgt, Company::default());
    }

    /** Source rows of $table with a value in any of $cols (counts only), in id windows. */
    private function nonNull(string $table, array $cols): int
    {
        $pk = Catalog::pk($table) ?? 'id';
        $src = $this->ctx->source();
        $n = 0;
        Windows::walk($table, implode('|', $cols), (int) $src->table($table)->min($pk), (int) $src->table($table)->max($pk), self::ENC_WINDOW,
            fn (int $lo, int $hi) => $src->table($table)->whereBetween($pk, [$lo, $hi])
                ->where(function ($q) use ($cols) {
                    foreach ($cols as $c) $q->orWhereNotNull($c);
                })->count(),
            function (int $c) use (&$n) {
                $n += $c;
            });

        return $n;
    }

    /** Rows of a source table: the server's estimate on MySQL (no count scan), count(*) elsewhere. */
    private function estimate(string $table): int
    {
        $db = $this->ctx->source();
        if ($db->getDriverName() === 'mysql') {
            return (int) ($db->selectOne('SELECT TABLE_ROWS AS v FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->v ?? 0);
        }

        return (int) $db->table($table)->count();
    }

    /** [encrypted values, of those the ones the source key cannot decrypt] in a source column (counts only). */
    private function encryptedCounts(string $table, string $col, bool $tryKey): array
    {
        $pk = Catalog::pk($table) ?? 'id';
        $encrypted = $bad = 0;
        $src = $this->ctx->source();
        $max = (int) $src->table($table)->max($pk);
        $min = (int) $src->table($table)->min($pk);
        // id windows, not chunkById: a mostly-null column would make each "next 2,000 non-null rows" read scan far
        // rows report_unmoved leaves out are never written: their values are neither held nor a blocker
        $skip = empty(Catalog::get($table)[3]['report_unmoved']) ? [] : self::unmoved($this->ctx, $table);
        $keep = $skip === [] ? null : Catalog::get($table)[3]['keep_moved'];
        Windows::walk($table, $col, $min, $max, self::ENC_WINDOW,
            fn (int $lo, int $hi) => $src->table($table)->whereBetween($pk, [$lo, $hi])->whereNotNull($col)
                ->when($keep !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull($keep)->orWhereNotIn($keep, array_keys($skip))))->pluck($col),
            function ($values) use ($tryKey, &$encrypted, &$bad) {
                foreach ($values as $v) {
                    if (!Context::looksEncrypted($v)) continue;
                    $encrypted++;
                    if ($tryKey && $this->ctx->undecryptable($v)) $bad++;
                }
            });

        return [$encrypted, $bad];
    }

    /**
     * The `--confirm-live` token: both databases, the company, the offset and the day (both servers keep adding rows,
     * so row counts are not in it). Another database, offset or day gives another token.
     */
    public function token(): string
    {
        $c = fn (array $x) => ($x['driver'] ?? '') . '|' . ($x['host'] ?? '') . '|' . ($x['port'] ?? '') . '|' . ($x['database'] ?? '');

        return substr(hash('sha256', implode("\n", [$c($this->ctx->source()->getConfig()), $c($this->ctx->target()->getConfig()), $this->ctx->co,
            $this->ctx->offset, now()->toDateString()])), 0, 12);
    }
}
