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
     * @return array{tables: array<int, array<string, mixed>>, blockers: array<int, string>, notes: array<int, string>, token: string}
     */
    public function plan(int $days = 60): array
    {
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
            if ($missing !== []) $blockers[] = "$table: the target has no column " . implode(', ', $missing) . ' (migrate the target first)';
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
            $tmax = (int) $ctx->own($table)->max($pk);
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
            [$encrypted, $bad] = $this->encryptedCounts($table, $col, $keyProblem === null);
            if ($encrypted === 0) continue;
            if ($keyProblem !== null) {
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
        foreach (Specials::unmappedPageIds($ctx) as $id) $blockers[] = "page id $id is used in the chat tables but has no botcake/page_id row in the source";
        $theirs = $ctx->target()->table('page_settings')->where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('active', true)
            ->pluck('value', 'page_name')->mapWithKeys(fn ($v, $k) => [mb_strtolower((string) $k) => (string) $v])->all();
        $targetPages = array_flip(array_map('mb_strtolower', Specials::pageNames($ctx->target(), $ctx, true)));
        foreach (Specials::pageNames($ctx->source(), $ctx) as $page) {
            $k = mb_strtolower($page);
            if (isset($theirs[$k]) && $theirs[$k] !== $ctx->co) $blockers[] = "page $page belongs to {$theirs[$k]} on the target";
            elseif (!isset($theirs[$k]) && isset($targetPages[$k])) $blockers[] = "page $page already has rows of the target's own company";
        }
        foreach ($this->uniqueRefusals() as $b) $blockers[] = $b;
        if (($ips = $this->allowedIps()) !== null) $notes[] = $ips;

        return ['tables' => $rows, 'blockers' => array_values(array_unique($blockers)), 'notes' => array_values(array_unique($notes)), 'token' => $this->token()];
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
        $this->ctx->source()->table($table)->whereNotNull($col)->select([$pk, $col])->orderBy($pk)
            ->chunkById(2000, function ($rows) use ($col, $tryKey, &$encrypted, &$bad) {
                foreach ($rows as $r) {
                    if (!Context::looksEncrypted($r->{$col})) continue;
                    $encrypted++;
                    if ($tryKey && $this->ctx->undecryptable($r->{$col})) $bad++;
                }
            }, $pk);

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
