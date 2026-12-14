<?php

namespace Tests\Feature\Company\S381;

use App\Models\ChecklistAiFollowup;
use App\Services\AiFollowups;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/SweepPeopleTestCase.php';

/**
 * Spec 381 L27: the checklist screens read and change only the viewer's company's rows. Opening the AI follow-ups
 * screen expires the stale drafts of the viewer's company only (the scheduled run keeps the server-wide upkeep), and the
 * Daily Checklist reads only the submissions of the viewer's company's tasks.
 */
class L27ChecklistTest extends SweepPeopleTestCase
{
    private function followup(\App\Models\User $staff, string $status, string $day): int
    {
        $f = ChecklistAiFollowup::create(['title' => 'Follow up ' . $staff->name, 'created_by' => $staff->id, 'review_status' => $status,
            'follows_date' => $day, 'is_active' => true]);
        $f->assignedUsers()->attach($staff->id);

        return (int) $f->id;
    }

    public function test_S_381_1_L27_ai_followups_screen_expires_only_the_viewers_company_drafts(): void
    {
        $this->twoCompaniesWithStaff();
        $yesterday = Carbon::now(AiFollowups::TZ)->subDay()->toDateString();
        $l = $this->followup($this->lina, 'draft', $yesterday);
        $i = $this->followup($this->ivo, 'draft', $yesterday);

        $this->signIn('likha');
        $this->get('/checklist/ai-followups')->assertOk();
        $status = fn (int $id) => DB::table('checklist_tasks')->where('id', $id)->value('review_status');
        $this->assertSame(['expired', 'draft'], [$status($l), $status($i)]);

        // The scheduled run (the server company's pass) still expires every company's.
        AiFollowups::run(Carbon::now(AiFollowups::TZ));
        $this->assertSame('expired', $status($i));
    }

    public function test_S_381_1_L27_daily_checklist_reads_only_the_viewers_company_submissions(): void
    {
        $this->twoCompaniesWithStaff();
        $this->signIn('incepxion');
        DB::enableQueryLog();
        $this->get('/checklist')->assertOk();
        $reads = array_values(array_filter(array_column(DB::getQueryLog(), 'query'),
            fn ($q) => preg_match('/from "checklist_submissions" where "date" = \?/', $q)));
        DB::disableQueryLog();
        $this->assertNotSame([], $reads);
        foreach ($reads as $q) $this->assertStringContainsString('"checklist_task_id" in (select', $q);
    }
}
