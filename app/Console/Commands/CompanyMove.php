<?php

namespace App\Console\Commands;

use App\Support\Company;
use App\Support\CompanyMove\Catalog;
use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Copier;
use App\Support\CompanyMove\Phases;
use App\Support\CompanyMove\Planner;
use App\Support\CompanyMove\StopRequested;
use App\Support\CompanyMove\Verifier;
use App\Support\CompanyMove\Windows;
use Illuminate\Console\Command;

/**
 * Spec 372: move one company's data from its own database (connection `source`) into this server's database, while
 * both servers work. Phases: setup (minutes; the company starts inactive), recent (minutes), the switch (by hand, not
 * here), history (hours, throttled, resumable), resync (changes since a time). --plan and --verify only read.
 *
 * Every write needs --target-is-copy (and the target's app_settings company_move.is_copy = 1) or
 * --confirm-live=<token> (the token --plan prints for these two databases, this offset and today).
 */
class CompanyMove extends Command
{
    protected $signature = 'company:move
        {--from= : The company to move (its database is the source connection)}
        {--plan : Read both databases and list what each phase does, and what stops it}
        {--phase= : setup, recent, catchup, history or resync}
        {--days=60 : recent: the orders and chats of the last N days}
        {--since= : resync: the rows changed on the source since this time (Y-m-d H:i:s)}
        {--max-rows-per-second=0 : history/catchup/resync: at most this many rows written per second (0 = no limit; required with --confirm-live for history and catchup)}
        {--table=* : Only these tables}
        {--offset= : The id offset (default config company_move.offset, 1,000,000,000)}
        {--verify : Compare every copied table with the source}
        {--full : --verify: read and compare every block (the checksum records of earlier verifies not used)}
        {--freeze-set : --verify: only what decides who sees what (users, orders and their company rows, pages, settings, the assigned names)}
        {--skip-undecryptable : Copy values an older source key encrypted unchanged (counted per table and column) instead of refusing}
        {--hold-encrypted : Rehearsal on a copy only (with --target-is-copy): without the source key, write encrypted values as NULL (counted) instead of refusing}
        {--stop : Ask a running copy to stop after its current batch}
        {--zero-dates : Read only: count the zero dates per date column of the source (every moved table, or --table); tables above 2M rows and counts past the source read cap are not counted}
        {--freeze-mark : Record now as the time the source company site was frozen (maintenance, scheduler, queues and workers stopped)}
        {--target-is-copy : The target is a copy, not the live database}
        {--confirm-live= : The token from --plan, to write to the live target}';

    protected $description = 'Move a company\'s data into this server, in phases (spec 372)';

    public function handle(): int
    {
        Company::flush();
        try {
            $ctx = new Context((string) $this->option('from'), $this->option('offset') !== null ? (int) $this->option('offset') : null);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $ctx->skipUndecryptable = (bool) $this->option('skip-undecryptable');
        if ($this->option('hold-encrypted')) {
            if (!$this->option('target-is-copy')) {
                $this->error('Refused: --hold-encrypted is for a rehearsal on a copy only; give it with --target-is-copy.');

                return self::FAILURE;
            }
            if ($ctx->target()->table('app_settings')->where('key', 'company_move.is_copy')->value('value') !== '1') {
                $this->error('Refused: --hold-encrypted, but the target has no app_settings company_move.is_copy = 1 (it is not a copy).');

                return self::FAILURE;
            }
            $ctx->holdEncrypted = true;
            $this->warn('Rehearsal: encrypted values are held (written as NULL, counted) while the source key is missing.');
        }
        $only = array_values(array_filter((array) $this->option('table')));
        foreach ($only as $t) {
            if (!array_key_exists($t, Catalog::tables())) {
                $this->error("Unknown table $t.");

                return self::FAILURE;
            }
        }

        if ($this->option('plan')) return $this->plan($ctx);
        if ($this->option('zero-dates')) {
            // 372q: read only, the source only (no lock, no guard): what the history phase will copy as zero dates
            $tables = $only !== [] ? $only : Phases::all();
            foreach (\App\Support\CompanyMove\ZeroDates::lines(\App\Support\CompanyMove\ZeroDates::count($ctx, $tables)) as $l) $this->line($l);

            return self::SUCCESS;
        }
        if ($this->option('verify')) {
            // 372p: verify takes the company lock like every run but a history worker; it reads tables a worker still writes
            if (!$ctx->lock()) return $this->lockRefused($ctx);
            try {
                return $this->verify($ctx, $only);
            } finally {
                $ctx->unlock();
            }
        }

        $phase = (string) $this->option('phase');
        if (!$this->option('stop') && !$this->option('freeze-mark') && !in_array($phase, Phases::NAMES, true)) {
            $this->error('Give --plan, --verify, --stop, --freeze-mark or --phase=' . implode('|', Phases::NAMES) . '.');

            return self::FAILURE;
        }
        // spec 372 review 10: on the live target, history and catchup run throttled, in batches of at most 1,000 rows
        if ($this->option('confirm-live') && !$this->option('target-is-copy') && in_array($phase, ['history', 'catchup'], true)
            && (int) $this->option('max-rows-per-second') <= 0) {
            $this->error("Refused: --phase=$phase on the live target needs --max-rows-per-second=N (the rate the live slow query log stays quiet at).");

            return self::FAILURE;
        }
        // 372k review B: on the live target history waits for the freeze: a warm history run would copy rows the source
        // still changes, and neither catchup (setup and recent only) nor resync brings those changes
        if ($phase === 'history' && $this->option('confirm-live') && !$this->option('target-is-copy') && $ctx->frozenAt() === null) {
            $this->error("Refused: --phase=history on the live target runs after the freeze (company:move --from={$ctx->co} --freeze-mark); before it, the source still changes rows history copies.");

            return self::FAILURE;
        }
        // 372k review A: after activation the target's rows are the company's own; a catchup would put them back to the frozen source's
        Company::flush();
        if ($phase === 'catchup' && Company::isActive($ctx->co)) {
            $this->error("Refused: {$ctx->co} is active on this server; catchup runs only between the freeze and company:activate (it would put the company's rows back to the source's).");

            return self::FAILURE;
        }
        // 372l M1: setup and recent are the warm copy: after activation they would put the company's settings and rows
        // back to the source's, and after a finished catchup past the freeze mark only catchup may write
        if (in_array($phase, ['setup', 'recent'], true)) {
            $c = json_decode((string) $ctx->target()->table('app_settings')->where('key', $ctx->catchupKey())->value('value'), true) ?: [];
            $frozen = $ctx->frozenAt();
            if (Company::isActive($ctx->co)) {
                $this->error("Refused: {$ctx->co} is active on this server; --phase=$phase would put its settings and rows back to the source's.");

                return self::FAILURE;
            }
            if ($frozen !== null && !empty($c['finished_at']) && ($c['started_at'] ?? '') >= $frozen) {
                $this->error("Refused: a full catchup after the freeze mark ({$frozen}) has finished; from here only catchup and --verify run before company:activate.");

                return self::FAILURE;
            }
        }
        if (($refusal = $this->childRefusal($ctx, $phase, $only)) !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }
        if (($refusal = $this->guard($ctx)) !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }
        if ($this->option('stop')) {
            // 372p: a time, not a flag: every run started before it stops; a run started later neither obeys nor clears it
            (new Copier($ctx))->writer()->setting($ctx->stopKey(), now()->format(Context::STOP_FORMAT));
            $this->info('Asked every running copy (all history workers) to stop after its current batch.');

            return self::SUCCESS;
        }
        if ($this->option('freeze-mark')) {
            $at = now()->toDateTimeString();
            $writer = (new Copier($ctx))->writer();
            // 372k review C, 372l S1: the source's sentinel (its database's write counter, max id and max updated_at per table,
            // the GTID set for a warning), read again after catchup and at activate; a counter that cannot be read refuses the mark
            try {
                foreach (\App\Support\CompanyMove\Freeze::record($ctx) as $w) $this->warn($w);
            } catch (\RuntimeException $e) {
                $this->error('Refused: ' . $e->getMessage());

                return self::FAILURE;
            }
            $writer->setting($ctx->frozenKey(), $at);
            $writer->setting(\App\Support\CompanyMove\Freeze::verifyKey($ctx), null);
            $this->info("Freeze recorded at $at. Run --phase=catchup now; company:activate {$ctx->co} waits for a full catchup that starts after this.");

            return self::SUCCESS;
        }
        // 372p: history with --table is a worker: a lock per table, refused while the company lock is in use; every other
        // run takes the company lock and is refused while any worker's table lock is in use
        if (!$ctx->lock($phase === 'history' && $only !== [] ? $only : [])) return $this->lockRefused($ctx);
        try {
            return $this->checkAndRun($ctx, $phase, $only);
        } finally {
            $ctx->unlock();
        }
    }

    private function lockRefused(Context $ctx): int
    {
        $this->error("Refused: another company:move run for {$ctx->co} is running (lock {$ctx->busyLock} on the target).");

        return self::FAILURE;
    }

    private function checkAndRun(Context $ctx, string $phase, array $only): int
    {
        $ctx->writes = true;
        if ($phase === 'resync' && !$this->validTime((string) $this->option('since'))) {
            $this->error('resync needs --since=<Y-m-d H:i:s> (the time the history copy started, or the switch).');

            return self::FAILURE;
        }

        $scope = Phases::scope($ctx, $phase, $this->phaseTables($phase, $only));
        $skipped = count(array_diff($this->phaseTables($phase, $only), $scope));
        if ($phase === 'catchup') {
            $this->line('Checks: the global ones only (catchup runs in the freeze window; the per-table scans ran for setup and recent, and --plan runs them all warm just before the freeze).');
        } else {
            $this->line(sprintf('Checks: the per-table source scans cover the %d table(s) this run writes%s.', count($scope),
                $skipped > 0 ? ", not the $skipped finished with nothing new" : ''));
        }
        $plan = (new Planner($ctx))->plan((int) $this->option('days'), $scope);
        if ($plan['blockers'] !== []) {
            $this->error('Refused; fix these first:');
            foreach ($plan['blockers'] as $b) $this->line('- ' . $b);

            return self::FAILURE;
        }

        return $this->runPhase($ctx, $phase, $only);
    }

    private function runPhase(Context $ctx, string $phase, array $only): int
    {
        // 372q: zero dates are copied exactly (the target session's sql_mode without NO_ZERO_DATE / NO_ZERO_IN_DATE)
        $ctx->allowZeroDates();
        $copier = new Copier($ctx);
        $writer = $copier->writer();
        // 372p: no reset of the stop flag here (a worker started after a --stop would cancel it for the others): a run obeys
        // only a stop written after its own start (Context::stopRequested)
        if ($this->output->isVerbose()) $copier->reporter = fn (string $line) => $this->line($line);
        if (($future = $ctx->ignoreFutureStop($ctx->target()->table('app_settings')->where('key', $ctx->stopKey())->value('value'))) !== null) {
            $this->warn("The stop time $future is in the future (a host clock ahead, or set by hand): this run ignores it. --stop writes a new one.");
        }
        $live = in_array($phase, ['history', 'resync', 'catchup'], true);
        $copier->live($live, (int) $this->option('max-rows-per-second'));
        $copier->liveTarget = $live && !$this->option('target-is-copy'); // history, catchup, resync on the live target: batches of 1,000
        $full = $phase === 'catchup' && $only === [];
        // a full catchup run is recorded: company:activate needs one that started after the freeze mark and finished
        if ($full) $writer->setting($ctx->catchupKey(), json_encode(['started_at' => now()->toDateTimeString(), 'finished_at' => null, 'frozen_at' => $ctx->frozenAt()]));
        $notCompared = [];
        $tables = $this->phaseTables($phase, $only);
        $cutoff = now()->subDays(max(1, (int) $this->option('days')))->toDateTimeString();
        $firstIds = [];
        $t0 = microtime(true);
        $table = null;
        try {
            foreach ($tables as $table) {
                $s = match ($phase) {
                    'recent' => $copier->copyRecent($table, $cutoff, $firstIds),
                    'resync' => $copier->resync($table, (string) $this->option('since')),
                    'catchup' => $copier->catchup($table),
                    default => $copier->copy($table),
                };
                if (!empty($s['no_updated_at'])) $notCompared[] = $table;
                unset($s['no_updated_at']);
                $this->line(sprintf('%-34s %s', $table, collect($s)->map(fn ($v, $k) => "$k " . (is_float($v) ? round($v, 1) : var_export($v, true)))->implode(', ')));
                // owner, 2026-12-14: the boardroom stays global; a credential of a shared agent is left out, not held, not refused
                if (!empty(Catalog::get($table)[3]['report_unmoved']) && in_array($phase, ['setup', 'catchup', 'history'], true)
                    && ($line = Planner::unmovedLine($ctx, $table)) !== null) $this->line($line);
            }
        } catch (StopRequested $e) {
            $this->warn($e->getMessage());

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->failed($ctx, $phase, $table, $e);

            return self::FAILURE;
        }
        if ($notCompared !== []) {
            $this->warn('Not compared (no updated_at; new rows and deletes only): ' . implode(', ', $notCompared) . '.');
        }
        if ($full && $ctx->frozenAt() !== null) {
            // 372k review C: the source changed while catchup ran (or it cannot be confirmed): this catchup does not count
            $check = \App\Support\CompanyMove\Freeze::check($ctx);
            foreach ($check['warnings'] as $w) $this->warn($w);
            if ($check['refusal'] !== null) {
                $this->error('Stopped: ' . $check['refusal']);

                return self::FAILURE;
            }
        }
        if ($full) {
            $c = json_decode((string) $ctx->target()->table('app_settings')->where('key', $ctx->catchupKey())->value('value'), true) ?: [];
            $writer->setting($ctx->catchupKey(), json_encode(['finished_at' => now()->toDateTimeString()] + $c));
        }
        if ($ctx->undecryptable !== []) {
            // counts only: never a value
            foreach ($ctx->undecryptable as $where => $n) $this->warn("$where: $n values the source key cannot decrypt were copied unchanged");
            \Illuminate\Support\Facades\Log::warning('COMPANY_MOVE_UNDECRYPTABLE', ['company' => $ctx->co, 'phase' => $phase, 'counts' => $ctx->undecryptable]);
        }
        $this->printHeld($ctx);
        if ($phase === 'setup') {
            Company::flush();
            $this->info("Setup done. The company is on this server but inactive (company.{$ctx->co}.active = 0 unless the row was already there) until php artisan company:activate {$ctx->co}.");
        }
        $this->info(sprintf('Phase %s done in %.1f s.', $phase, microtime(true) - $t0));

        return self::SUCCESS;
    }

    /**
     * The table, the exception class and its message on screen; laravel.log gets the exception with its trace. A
     * database error (QueryException, also as a cause) carries the SQL and its bindings in its message: for those only
     * the SQLSTATE, the driver code and the table, and a trace of file:line without arguments (spec 372 review 9).
     */
    private function failed(Context $ctx, string $phase, ?string $table, \Throwable $e): void
    {
        $query = null;
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof \Illuminate\Database\QueryException || $x instanceof \PDOException) {
                $query = $x;
                break;
            }
        }
        $where = $table === null ? '' : "$table: ";
        if ($query === null) {
            \Illuminate\Support\Facades\Log::error('COMPANY_MOVE_FAILED', ['company' => $ctx->co, 'phase' => $phase, 'table' => $table, 'exception' => $e]);
            $this->error($where . get_class($e) . ': ' . $e->getMessage());

            return;
        }
        $info = $query->errorInfo ?? null;
        $state = (string) ($info[0] ?? (is_string($query->getCode()) ? $query->getCode() : '?'));
        $code = (string) ($info[1] ?? '?');
        $trace = array_map(fn ($f) => ($f['file'] ?? '?') . ':' . ($f['line'] ?? '?') . ' ' . ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? ''), $e->getTrace());
        \Illuminate\Support\Facades\Log::error('COMPANY_MOVE_FAILED', ['company' => $ctx->co, 'phase' => $phase, 'table' => $table,
            'class' => get_class($e), 'query_class' => get_class($query), 'sqlstate' => $state, 'driver_code' => $code,
            'trace' => array_slice($trace, 0, 40)]);
        $this->error($where . get_class($query) . ": SQLSTATE $state, driver code $code (the query and its values are not shown)");
    }

    /**
     * --table: a table whose id columns point at another moved table that is neither copied yet nor given before it
     * would get ids that point at nothing (spec 372 review 15).
     */
    private function childRefusal(Context $ctx, string $phase, array $only): ?string
    {
        if ($only === [] || !in_array($phase, Phases::NAMES, true)) return null;
        $missing = [];
        foreach ($this->phaseTables($phase, $only) as $i => $table) {
            [, , $ids] = Catalog::get($table);
            $refs = array_values($ids);
            if (isset(Phases::RECENT[$table]['parent'])) $refs[] = Phases::RECENT[$table]['parent'][1];
            foreach (array_unique($refs) as $ref) {
                if ($ref === $table || Catalog::strategy($ref) === 'skip' || in_array($ref, $only, true)) continue;
                if ($ctx->progress($ref) === null) $missing[] = "$table needs $ref";
            }
        }

        return $missing === [] ? null : 'Refused: --table without the tables it points at, which are not copied yet: '
            . implode('; ', array_unique($missing)) . '. Give those with --table too, or run them first.';
    }

    /** @return array<int, string> the tables a phase goes through, in copy order */
    private function phaseTables(string $phase, array $only): array
    {
        $setup = Phases::setup();
        $tables = match ($phase) {
            'setup' => $setup,
            'recent' => Phases::recent(),
            // catchup: the tables the company works with from minute one (setup) and the recent ones
            'catchup' => array_values(array_filter(Phases::all(), fn ($t) => in_array($t, $setup, true) || isset(Phases::RECENT[$t]))),
            // history: everything but the setup tables (catchup made them level after the freeze; the source stays frozen)
            'history' => array_values(array_diff(Phases::all(), $setup)),
            default => Phases::all(),
        };

        return $only !== [] ? array_values(array_intersect($tables, $only)) : $tables;
    }

    private function plan(Context $ctx): int
    {
        // one progress line per windowed read (table, column, time since the plan started, the window), so a slow read on
        // a cold disk shows it is still moving
        $t0 = microtime(true);
        Windows::$reporter = fn (string $line) => $this->line(sprintf('[%7.1f s] %s', microtime(true) - $t0, $line));
        try {
            $p = (new Planner($ctx))->plan((int) $this->option('days'));
        } finally {
            Windows::$reporter = null;
        }
        $this->table(['table', 'phase', 'strategy', 'source rows', 'recent rows', 'target max id', 'new AUTO_INCREMENT', 'status'],
            array_map(fn ($r) => [$r['table'], $r['phase'], $r['strategy'], $r['rows'], $r['recent'] ?? '', $r['target_max'] ?? '', $r['auto_increment'] ?? '', $r['status']], $p['tables']));
        foreach ($p['notes'] as $n) $this->line('note: ' . $n);
        if ($p['blockers'] !== []) {
            $this->error('Refused (' . count($p['blockers']) . '):');
            foreach ($p['blockers'] as $b) $this->line('- ' . $b);

            return self::FAILURE;
        }
        $this->info('No blockers. Token for --confirm-live today: ' . $p['token']);

        return self::SUCCESS;
    }

    private function verify(Context $ctx, array $only): int
    {
        $bad = 0;
        // 372j: in the freeze only the tables that decide who sees what; the full verify runs right after activation
        if ($this->option('freeze-set') && $only === []) $only = Phases::FREEZE_VERIFY;
        $verifier = new Verifier($ctx, (bool) $this->option('full'));
        foreach ($verifier->verify($only ?: null) as $table => $r) {
            $ok = Verifier::clean($r);
            $bad += $ok ? 0 : 1;
            $this->line(sprintf('%-34s %s expected %d, found %d, missing %d, extra %d, differ %d%s, kept %d%s%s%s', $table, $ok ? 'OK  ' : 'DIFF',
                $r['expected'], $r['found'], $r['missing'], $r['extra'], $r['differ'], $r['columns'] ? ' (' . implode(', ', $r['columns']) . ')' : '',
                $r['kept'], ($r['changed'] ?? 0) > 0 ? ", changed on the target after the freeze {$r['changed']}" : '', $this->leftOutText($table) === null ? '' : sprintf($this->leftOutText($table), $r['skip_on'] ?? 0, $r['shared'] ?? 0, $r['stress'] ?? 0),
                $r['first'] ? ' first ' . implode(', ', $r['first']) : '')
                . (isset($r['blocks_read']) ? ", blocks read {$r['blocks_read']}, skipped {$r['blocks_skipped']}" : '')
                . ', seconds ' . ($r['seconds'] ?? 0));
        }
        // the rows report_unmoved leaves out (br_credentials of shared agents): counted, not differences
        foreach ($only ?: Phases::all() as $t) {
            if (!empty(Catalog::get($t)[3]['report_unmoved']) && $ctx->progress($t) !== null && ($line = Planner::unmovedLine($ctx, $t)) !== null) $this->line($line);
        }
        if ($this->option('freeze-set')) {
            $c = $verifier->companyRows();
            foreach ($c['lines'] as $l) $this->line($l);
            $bad += $c['bad'];
            // 372k: company:activate needs a clean freeze-set verify after the last catchup (only a whole one counts)
            if ($only === Phases::FREEZE_VERIFY) {
                $catchup = json_decode((string) $ctx->target()->table('app_settings')->where('key', $ctx->catchupKey())->value('value'), true) ?: [];
                (new Copier($ctx))->writer()->setting(\App\Support\CompanyMove\Freeze::verifyKey($ctx), json_encode(['at' => now()->toDateTimeString(),
                    'clean' => $bad === 0, 'catchup_finished_at' => $catchup['finished_at'] ?? null]));
            }
        }
        // app_settings is not in the table pass: count its held values (read only, nothing written)
        if ($ctx->holdEncrypted) (new \App\Support\CompanyMove\Specials($ctx, new Copier($ctx)))->settingsPlan(true);
        $this->printHeld($ctx);
        $bad === 0 ? $this->info('Verify: every copied table matches.') : $this->error("Verify: $bad tables differ.");

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The left-out counts --verify prints for a table (owner's rulings 2026-12-13): skip_on (the target holds the value, e.g.
     * a waybill), shared_pages (shared channel names) and page_ids (stress-test page ids); null for a table with none.
     * sprintf: skip_on, shared, stress.
     */
    private function leftOutText(string $table): ?string
    {
        $o = \App\Support\CompanyMove\Catalog::get($table)[3] ?? [];
        $parts = [];
        if (!empty($o['skip_on'])) $parts[] = 'held by the target %1$d';
        if (!empty($o['shared_pages'])) $parts[] = 'shared channel names %2$d';
        if (!empty($o['page_ids'])) $parts[] = 'stress test %3$d';

        return $parts === [] ? null : ', left out: ' . implode(', ', $parts);
    }

    /** null when writing is allowed. */
    private function guard(Context $ctx): ?string
    {
        if ($ctx->sameDatabase()) return 'Refused: source and target are the same database.';
        if ($this->option('target-is-copy')) {
            $marker = $ctx->target()->table('app_settings')->where('key', 'company_move.is_copy')->value('value');

            return $marker === '1' ? null : 'Refused: --target-is-copy, but the target has no app_settings company_move.is_copy = 1.';
        }
        $token = (string) $this->option('confirm-live');
        if ($token === '') return 'Refused: give --target-is-copy (a copy) or --confirm-live=<token from --plan> (the live target).';

        return hash_equals((new Planner($ctx))->token(), $token) ? null : 'Refused: the --confirm-live token does not match these databases, offset and day; run --plan again.';
    }

    /** --hold-encrypted: the encrypted values held per table and column (counts only, never a value). */
    private function printHeld(Context $ctx): void
    {
        foreach ($ctx->held as $where => $n) $this->warn("$where: $n encrypted value(s) held (no source key, rehearsal)");
    }

    private function validTime(string $t): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $t);
    }
}
