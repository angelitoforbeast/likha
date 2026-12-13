<?php

namespace App\Console\Commands;

use App\Services\AiFollowups;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Ang Marketing head (spec 293): gumagawa ng draft na follow-up para sa marketing staff na late o not_approved ang
 * checklist task ngayong araw (bawat 30 minuto, 9 AM hanggang 9 PM Manila, via scheduler). Ang expiry ng mga lumang
 * draft at ang Done events ay laging ginagawa; ang pag-draft ay kapag naka-on lang sa /checklist/ai-followups.
 *
 * Spec 368e merge: one pass per active company (Company::forEachActive): each company drafts only for its own staff,
 * under its own switch, auto-approve and budget, and one company's failure does not stop the next. One company: one
 * pass, the output line as before.
 */
class ChecklistAiFollowups extends Command
{
    protected $signature   = 'checklist:ai-followups';
    protected $description = 'Draft AI follow-ups for late or not approved marketing checklist tasks (CEO approves them)';

    public function handle(): int
    {
        if (!Schema::hasTable('checklist_tasks') || !Schema::hasColumn('checklist_tasks', 'origin')) {
            return self::SUCCESS;
        }
        $failed = Company::forEachActive(function (string $co) {
            $s = AiFollowups::run(Carbon::now(AiFollowups::TZ));
            $line = $s['enabled']
                ? "ai-followups: {$s['candidates']} candidate(s), {$s['drafted']} drafted, {$s['skipped']} over the daily cap, {$s['failed']} failed"
                    . ($s['budget_reached'] ? ', budget reached' : '')
                : 'ai-followups: off (or no deadline left today), nothing drafted';
            $this->info(Company::isDefault($co) ? $line : "[{$co}] {$line}");
        });
        if ($failed !== []) {
            // Review 2 of 368e: every company had its turn; a failed pass still fails the run (the scheduler sees it).
            $this->error('ai-followups failed for: ' . implode(', ', $failed) . ' (COMPANY_RUN_FAILED in the log)');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
