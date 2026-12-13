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
        {--phase= : setup, recent, history or resync}
        {--days=60 : recent: the orders and chats of the last N days}
        {--since= : resync: the rows changed on the source since this time (Y-m-d H:i:s)}
        {--max-rows-per-second=0 : history/resync: at most this many rows per second (0 = no limit)}
        {--table=* : Only these tables}
        {--offset= : The id offset (default config company_move.offset, 1,000,000,000)}
        {--verify : Compare every copied table with the source}
        {--skip-undecryptable : Copy values an older source key encrypted unchanged (counted per table and column) instead of refusing}
        {--hold-encrypted : Rehearsal on a copy only (with --target-is-copy): without the source key, write encrypted values as NULL (counted) instead of refusing}
        {--stop : Ask a running copy to stop after its current batch}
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
        if ($this->option('verify')) return $this->verify($ctx, $only);

        $phase = (string) $this->option('phase');
        if (!$this->option('stop') && !in_array($phase, Phases::NAMES, true)) {
            $this->error('Give --plan, --verify, --stop or --phase=' . implode('|', Phases::NAMES) . '.');

            return self::FAILURE;
        }
        if (($refusal = $this->guard($ctx)) !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }
        if ($this->option('stop')) {
            (new Copier($ctx))->writer()->setting($ctx->stopKey(), '1');
            $this->info('Asked the running copy to stop after its current batch.');

            return self::SUCCESS;
        }
        if ($phase === 'resync' && !$this->validTime((string) $this->option('since'))) {
            $this->error('resync needs --since=<Y-m-d H:i:s> (the time the history copy started, or the switch).');

            return self::FAILURE;
        }

        $scope = Phases::scope($ctx, $phase, $this->phaseTables($phase, $only));
        $skipped = count(array_diff($this->phaseTables($phase, $only), $scope));
        $this->line(sprintf('Checks: the per-table source scans cover the %d table(s) this run writes%s.', count($scope),
            $skipped > 0 ? ", not the $skipped finished with nothing new" : ''));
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
        $copier = new Copier($ctx);
        $writer = $copier->writer();
        $writer->setting($ctx->stopKey(), '0');
        $live = in_array($phase, ['history', 'resync'], true);
        $copier->live($live, (int) $this->option('max-rows-per-second'));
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
                    default => $copier->copy($table),
                };
                $this->line(sprintf('%-34s %s', $table, collect($s)->map(fn ($v, $k) => "$k " . (is_float($v) ? round($v, 1) : var_export($v, true)))->implode(', ')));
            }
        } catch (StopRequested $e) {
            $this->warn($e->getMessage());

            return self::SUCCESS;
        } catch (\Throwable $e) {
            // the whole exception with its trace goes to laravel.log; the screen gets the table, the class and the message
            \Illuminate\Support\Facades\Log::error('COMPANY_MOVE_FAILED', ['company' => $ctx->co, 'phase' => $phase, 'table' => $table, 'exception' => $e]);
            $this->error(($table === null ? '' : "$table: ") . get_class($e) . ': ' . $e->getMessage());

            return self::FAILURE;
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

    /** @return array<int, string> the tables a phase goes through, in copy order */
    private function phaseTables(string $phase, array $only): array
    {
        $tables = match ($phase) {
            'setup' => Phases::setup(),
            'recent' => Phases::recent(),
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
        foreach ((new Verifier($ctx))->verify($only ?: null) as $table => $r) {
            $ok = Verifier::clean($r);
            $bad += $ok ? 0 : 1;
            $this->line(sprintf('%-34s %s expected %d, found %d, missing %d, extra %d, differ %d%s, kept %d%s%s', $table, $ok ? 'OK  ' : 'DIFF',
                $r['expected'], $r['found'], $r['missing'], $r['extra'], $r['differ'], $r['columns'] ? ' (' . implode(', ', $r['columns']) . ')' : '',
                $r['kept'], $this->leftOutText($table) === null ? '' : sprintf($this->leftOutText($table), $r['skip_on'] ?? 0, $r['shared'] ?? 0, $r['stress'] ?? 0),
                $r['first'] ? ' first ' . implode(', ', $r['first']) : ''));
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
