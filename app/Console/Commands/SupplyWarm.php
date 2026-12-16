<?php

namespace App\Console\Commands;

use App\Services\Jnt\SupplyReport;
use Illuminate\Console\Command;

/**
 * Spec 408: builds the copy of /jnt/supply's first and last order dates per item (the orders up to the day before
 * yesterday; SupplyReport::warmItemDates) for the company, so neither the page nor the bot's `supply` read groups every
 * order. Every 2 hours (the schedule); the page reads the days since live and shows when the copy was built. A build
 * already running (its lock) is skipped; a failed build keeps the copy there.
 */
class SupplyWarm extends Command
{
    use \App\Console\Concerns\RunsForCompany; // spec 368: --company

    protected $signature = 'supply:warm';

    protected $description = 'Build the copy of the /jnt/supply first and last order dates per item (the closed days)';

    public function handle(): int
    {
        $r = app(SupplyReport::class)->warmItemDates();
        if (!$r['ok']) {
            $this->warn("The supply item dates were not built ({$r['error']}); the copy there is kept.");

            return self::FAILURE;
        }
        if ($r['busy']) {
            $this->line('Skipped: a build of the supply item dates is running.');

            return self::SUCCESS;
        }
        $this->line("Built the supply item dates in {$r['ms']} ms: {$r['rows']} item and page rows before {$r['cutoff']}.");

        return self::SUCCESS;
    }
}
