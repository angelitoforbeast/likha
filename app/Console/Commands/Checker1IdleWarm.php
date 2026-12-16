<?php

namespace App\Console\Commands;

use App\Services\SiteReads\Pages\Checker1\Checker1IdleSummaryRead;
use Illuminate\Console\Command;

/**
 * Spec 409: builds the copy of the bot's `checker1-idle-summary` read for its default range (the last 7 days) of the
 * whole company (Checker1IdleSummaryRead::warm), so the read serves it instead of reading 38 days of orders each time.
 * Every 10 minutes (the schedule); the read says when the copy was built (`copy_built_at`). A build already running (its
 * lock) is skipped; a failed build keeps the copy there.
 */
class Checker1IdleWarm extends Command
{
    use \App\Console\Concerns\RunsForCompany; // spec 368: --company

    protected $signature = 'checker1:idle-warm';

    protected $description = 'Build the copy of the Checker 1 idle summary read for its default range (the last 7 days)';

    public function handle(): int
    {
        $r = Checker1IdleSummaryRead::warm();
        if (!$r['ok']) {
            $this->warn("The Checker 1 idle summary was not built ({$r['error']}); the copy there is kept.");

            return self::FAILURE;
        }
        if ($r['busy']) {
            $this->line('Skipped: a build of the Checker 1 idle summary is running.');

            return self::SUCCESS;
        }
        $this->line("Built the Checker 1 idle summary in {$r['ms']} ms from {$r['rows']} orders.");

        return self::SUCCESS;
    }
}
