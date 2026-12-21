<?php

namespace App\Console\Commands;

use App\Http\Controllers\SummaryOverallController;
use App\Support\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Spec 455: computes /summary/overall's default view (the last 30 days, All Pages, as a CEO sees it) for every active
 * company, as that company (Company::forEachActive runs each pass inside Company::runAs), and stores it under the key the
 * page reads (SummaryOverallController::warmDefault), so the first open is answered from the copy. Every 10 minutes (the
 * schedule). One log line per company with the milliseconds it took; a company whose pass fails is logged and the others
 * still run.
 */
class SummaryWarm extends Command
{
    protected $signature = 'summary:warm';

    protected $description = 'Compute and cache the Overall Summary default view (last 30 days, All Pages) of every active company';

    public function handle(): int
    {
        $failed = Company::forEachActive(function (string $co) {
            $t0 = microtime(true);
            try {
                $entry = app(SummaryOverallController::class)->warmDefault();
            } catch (\Throwable $e) {
                $ms = (int) round((microtime(true) - $t0) * 1000);
                Log::warning('SUMMARY_WARM failed', ['company' => $co, 'ms' => $ms, 'error' => $e->getMessage()]);
                $this->warn("{$co}: failed after {$ms} ms ({$e->getMessage()})");

                throw $e;
            }
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $rows = count($entry['payload']['ads_daily'] ?? []);
            $kb = (int) ceil(strlen(serialize($entry)) / 1024);
            Log::info('SUMMARY_WARM', ['company' => $co, 'ms' => $ms, 'rows' => $rows, 'kb' => $kb]);
            $this->line("{$co}: {$ms} ms, {$rows} rows, {$kb} KB");
        });

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
