<?php

namespace Tests\Feature\Company\S368e\M;

require_once dirname(__DIR__) . '/E2/SliceE2TestCase.php';

use App\Models\ChecklistAiFollowup;
use App\Models\ChecklistTask;
use App\Models\User;
use App\Services\AiFollowups;
use App\Services\ChecklistBadge;
use App\Support\Company;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Company\S368e\E2\SliceE2TestCase;

/**
 * Spec 368e merge, two companies (likha is the server's company, incepxion the second):
 * - E2 open question 1: the AI follow-up settings (switch, auto-approve, budget, prices) are each company's own; the
 *   drafting run goes company by company, each drafting only for its own staff under its own switch and budget;
 * - E2 open question 2: the checklist badge's "late in the team" counts the viewer's company's staff (owner: all);
 * - E1 open question 2: the owner's No company list names only senders with no mapping;
 * - E1 open question 4: the Page Settings grid has no row for a name whose only setting is its company row.
 */
class MergeItemsCompanyTest extends SliceE2TestCase
{
    /** @var list<string> the user ids the OpenAI calls were made for (from the prompt's first name) */
    private array $openAi = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        Carbon::setTestNow('2026-11-18 16:00:00'); // a Wednesday, 4 PM Manila: a 3:30 PM deadline is late
        Http::swap(new Factory(app('events')));
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => function () {
            $this->openAi[] = 'call';

            return Http::response(['choices' => [['message' => ['content' => json_encode(['message' => 'Hi, please post it by 5:00 PM. Thank you!', 'deadline' => '17:00'])]]],
                'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 100, 'total_tokens' => 1100]]);
        }]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lateTask(User $u): ChecklistTask
    {
        $t = ChecklistTask::create(['title' => 'Post 3 stories of ' . $u->name, 'type' => 'any', 'is_active' => true,
            'frequency' => 'daily', 'deadline_time' => '15:30', 'submission_type' => 'individual']);
        DB::table('checklist_tasks')->where('id', $t->id)->update(['created_at' => '2026-11-01 08:00:00']);
        $t->assignedUsers()->sync([$u->id]);

        return $t;
    }

    private function settingsOf(string $co): array
    {
        return Company::as($co, fn () => AiFollowups::settings());
    }

    // ---- E2 Q1: settings ----

    public function test_368e_m_each_company_has_its_own_ai_followup_settings(): void
    {
        $this->signIn('likha');
        $this->postJson('/checklist/ai-followups/settings', ['enabled' => true, 'monthly_cap_php' => 500])->assertOk();
        $this->assertSame('1', DB::table('app_settings')->where('key', 'ai_followups.enabled')->value('value'), 'the server company keeps the plain key');

        // Incepxion starts off (the server's switch is not taken over) and keeps its own values.
        $this->assertFalse($this->settingsOf('incepxion')['enabled']);
        $this->signIn('incepxion');
        $this->assertFalse($this->get('/checklist/ai-followups')->assertOk()->viewData('settings')['enabled']);
        $this->postJson('/checklist/ai-followups/settings', ['enabled' => true, 'monthly_cap_php' => 100])->assertOk();
        $this->postJson('/checklist/ai-followups/settings', ['auto_approve' => true])->assertOk();
        $this->assertSame('1', DB::table('app_settings')->where('key', 'company.incepxion.ai_followups.enabled')->value('value'));

        $i = $this->settingsOf('incepxion');
        $l = $this->settingsOf('likha');
        $this->assertSame([true, true, 100.0], [$i['enabled'], $i['auto_approve'], $i['monthly_cap_php']]);
        $this->assertSame([true, false, 500.0], [$l['enabled'], $l['auto_approve'], $l['monthly_cap_php']]);

        // Incepxion switches off: the server company's switch stays on.
        $this->postJson('/checklist/ai-followups/settings', ['enabled' => false])->assertOk();
        $this->assertTrue($this->settingsOf('likha')['enabled']);
        $this->assertFalse($this->settingsOf('incepxion')['enabled']);
    }

    // ---- E2 Q1: the drafting run ----

    public function test_368e_m_the_run_drafts_each_company_s_staff_under_its_own_switch(): void
    {
        $l = $this->person('likha', 'Marketing');
        $i = $this->person('incepxion', 'Marketing');
        $this->lateTask($l);
        $this->lateTask($i);
        Company::as('likha', fn () => AiFollowups::saveSettings(['enabled' => true]));

        // Only likha is on: only likha's staff get a draft.
        $this->artisan('checklist:ai-followups')->assertExitCode(0);
        $people = fn () => ChecklistAiFollowup::with('assignedUsers:id')->get()->map(fn ($f) => (int) $f->person()?->id)->sort()->values()->all();
        $this->assertSame([(int) $l->id], $people());
        $this->assertCount(1, $this->openAi);

        // Incepxion turns its own switch on: its staff get theirs, likha's are not drafted twice.
        Company::as('incepxion', fn () => AiFollowups::saveSettings(['enabled' => true]));
        $this->artisan('checklist:ai-followups')->assertExitCode(0);
        $this->assertSame(collect([(int) $l->id, (int) $i->id])->sort()->values()->all(), $people());
        $this->assertCount(2, $this->openAi);
    }

    public function test_368e_m_each_company_spends_against_its_own_budget(): void
    {
        $l = $this->person('likha', 'Marketing');
        $i = $this->person('incepxion', 'Marketing');
        foreach ([[$l, 0.5], [$i, 0.01]] as [$u, $usd]) {
            $t = $this->lateTask($u);
            $f = ChecklistAiFollowup::create(['title' => $t->title, 'description' => 'x', 'deadline_time' => '17:00', 'follows_task_id' => $t->id,
                'follows_date' => '2026-11-18', 'follows_reason' => 'late', 'review_status' => 'draft', 'ai_draft' => ['message' => 'x'], 'ai_cost_usd' => $usd]);
            $f->assignedUsers()->sync([$u->id]);
        }
        $now = Carbon::now('Asia/Manila');
        $this->assertEqualsWithDelta(0.5, Company::as('likha', fn () => AiFollowups::monthSpendUsd($now)), 0.0001);
        $this->assertEqualsWithDelta(0.01, Company::as('incepxion', fn () => AiFollowups::monthSpendUsd($now)), 0.0001);
    }

    // ---- E2 Q2: the checklist badge's team count ----

    /** Spec 381 L23: the owner's (default company's CEO's) team count is its company's too, not everyone's. */
    public function test_368e_m_the_badge_team_count_is_the_viewer_s_company_s_the_owner_s_too(): void
    {
        $this->lateTask($this->person('likha', 'Marketing'));
        $this->lateTask($this->person('incepxion', 'Marketing'));
        $this->lateTask($this->person('incepxion', 'Marketing'));
        $ceoI = $this->person('incepxion', 'CEO');
        $owner = $this->person('likha', 'CEO');

        $this->assertSame(2, ChecklistBadge::forUser($ceoI)['team']);
        $this->assertSame(1, ChecklistBadge::forUser($owner)['team']);
    }

    // ---- E1 Q2: the owner's No company list ----

    public function test_368e_m_the_no_company_list_names_only_senders_with_no_mapping(): void
    {
        DB::table('page_sender_mappings')->insert(['PAGE' => 'TELE SALES 1', 'SENDER_NAME' => 'Tele Sender', 'created_at' => now(), 'updated_at' => now()]);
        $this->jnt('Tele Sender', ['waybill_number' => 'WBT1']);  // mapped, unstamped: the server company's (368e item 4)
        $this->jnt('Nobody', ['waybill_number' => 'WBN1']);       // no mapping
        $this->signIn('likha');

        $senders = $this->get('/owner/no-company')->assertOk()->viewData('senders');
        $this->assertSame(['Nobody'], array_column($senders, 'sender'));
        $this->assertSame(['No sender mapping'], array_column($senders, 'why'));
    }

    // ---- E1 Q4: the Page Settings grid ----

    public function test_368e_m_a_name_with_only_its_company_row_has_no_grid_row_and_stays_tagged(): void
    {
        \App\Models\PageSetting::create(['page_name' => 'TELE SALES 1', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
        app(\App\Services\PageSettings::class)->set('Shop L', 'botcake', 'page_id', '1001');
        Company::flush();
        $this->signIn('likha');

        $rows = collect($this->get('/chatblast/page-settings')->assertOk()->viewData('grid')['rows'])->pluck('name')->all();
        $this->assertContains('Shop L', $rows);
        $this->assertNotContains('TELE SALES 1', $rows);
        $this->assertSame('likha', Company::tagOf('TELE SALES 1'));

        // With orders in the window it shows, as before tag-own.
        $this->macro('TELE SALES 1', ['ts_date' => now('Asia/Manila')->toDateString() . ' 10:00:00']);
        \Illuminate\Support\Facades\Cache::flush();
        $rows = collect($this->get('/chatblast/page-settings')->assertOk()->viewData('grid')['rows'])->pluck('name')->all();
        $this->assertContains('TELE SALES 1', $rows);
    }
}
