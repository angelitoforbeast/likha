<?php

namespace App\Console\Commands;

use App\Jobs\RunPromoAnalysis;
use App\Services\Chatbot\PromoAi;
use Illuminate\Console\Command;

/**
 * Spec 377: the "Promo (AI)" analysis of /chatbot/pages.
 * - No option, or --queue (e.g. once after a deploy): queues the daily run (every page with the bot On; a page whose text, ads included, did not change is not
 *   asked again). --sync: runs it here.
 * - --changed: the save sweep (every 2 minutes): only when a botfield, an ad group or a flow was saved (PromoAi::markChanged)
 *   at least DEBOUNCE seconds ago, and then only the pages whose non-ad text changed.
 * - --force: asks again even when nothing changed (with --page: one page).
 */
class ChatbotPromoAnalyse extends Command
{
    protected $signature = 'chatbot:promo-analyse {--page= : One page name} {--changed : The save sweep} {--force : Ask the AI again even when nothing changed} {--sync : Run now instead of queueing} {--queue : Queue the daily run now (e.g. once after a deploy)}';
    protected $description = 'Find where each chatbot page first shows the shipping fee (Promo (AI) column of /chatbot/pages)';

    public function handle(): int
    {
        $page = trim((string) $this->option('page'));
        $page = $page === '' ? null : $page;
        if ($this->option('queue') && ($this->option('sync') || $this->option('changed') || $this->option('force'))) {
            $this->error('--queue queues the daily run; it cannot go with --sync, --changed or --force.');

            return self::FAILURE;
        }
        if ($this->option('changed')) {
            if (!PromoAi::takeChanged()) return self::SUCCESS;
            $this->report(app()->call([new RunPromoAnalysis($page, 'changed'), 'handle']));

            return self::SUCCESS;
        }
        $job = new RunPromoAnalysis($page, $this->option('force') ? 'force' : 'daily');
        if ($this->option('sync')) {
            $this->report(app()->call([$job, 'handle']));
        } else {
            dispatch($job);
            $this->info('Queued the promo analysis for ' . ($page ?? 'every chatbot page') . '.');
        }

        return self::SUCCESS;
    }

    private function report(array $count): void
    {
        ksort($count);
        $this->info($count ? implode(', ', array_map(fn ($k, $n) => $k . ': ' . $n, array_keys($count), $count)) : 'No page.');
    }
}
