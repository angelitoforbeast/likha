<?php

namespace Tests\Feature\Company\S368e\E2;

require_once __DIR__ . '/SliceE2TestCase.php';

use App\Models\AllowedIp;
use App\Models\ChecklistAiFollowup;
use App\Models\ChecklistSubmission;
use App\Models\ChecklistTask;
use App\Models\PageSetting;
use App\Models\PlaybookProblem;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368e slice E2: with one company on the server every screen and command this slice changed sends the SQL it sent at
 * the base (fixture recorded at 4a256929, before any change of this slice), with the company rows switch off and on:
 * chatbot:forbeast-watch, the task lists and saves, the Daily Checklist (lists, report, history, saves, bulk, a
 * submission's logs), the AI follow-ups inbox and review, the playbook, the allowed IPs and the roles.
 */
class OneCompanySqlTest extends SliceE2TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-sql.json';

    public function test_368e_e2_one_company_the_sql_of_the_changed_screens_equals_the_base(): void
    {
        if (!Schema::hasColumn('roles', 'access_level')) {
            Schema::table('roles', fn ($t) => $t->integer('access_level')->nullable());
        }
        config(['services.gateway.url' => 'https://gw.example.test', 'services.gateway.key' => 'gwkey']);
        Http::fake(['*' => Http::response(['connected' => false, 'can_send' => false], 200)]);
        $out = [];
        foreach ([false, true] as $rows) {
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) PageSetting::create(['page_name' => 'Shop L', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
            Company::flush();
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured($rows ? 'r' : 'n');
        }

        if (getenv('S368E_E2_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
    }

    /** @return array<string, array<int, string>> step => SQL */
    private function measured(string $tag): array
    {
        $staff = $this->person('likha', 'Marketing');
        $ceo = $this->signIn('likha');
        $settings = app(PageSettings::class);
        $settings->set('Shop W ' . $tag, 'botcake', 'page_id', $tag === 'r' ? '9001' : '9002');
        $settings->set('Shop W ' . $tag, 'chatbot', 'provider', 'gateway');
        $settings->set('Shop W ' . $tag, 'forbeast', 'token', 'tok', true, null, true);

        $task = (int) $this->teamTask($staff, $ceo, 'Team ' . $tag);
        $open = ChecklistTask::create(['title' => 'Open ' . $tag, 'type' => 'note', 'is_active' => true, 'created_by' => $ceo->id]);
        $assigned = ChecklistTask::create(['title' => 'Assigned ' . $tag, 'type' => 'note', 'is_active' => true, 'created_by' => $ceo->id]);
        $assigned->assignedUsers()->sync([$staff->id]);
        $gone = ChecklistTask::create(['title' => 'Gone ' . $tag, 'type' => 'note', 'is_active' => true, 'created_by' => $ceo->id]);
        $sub = ChecklistSubmission::create(['checklist_task_id' => $assigned->id, 'user_id' => $staff->id, 'date' => now()->toDateString(), 'notes' => 'n']);
        $f = ChecklistAiFollowup::create(['title' => 'F ' . $tag, 'description' => 'Follow ' . $tag, 'deadline_time' => '21:00',
            'follows_task_id' => $assigned->id, 'follows_date' => now('Asia/Manila')->toDateString(), 'follows_reason' => 'late',
            'review_status' => 'draft', 'ai_draft' => ['message' => 'm', 'deadline' => '21:00'], 'ai_cost_usd' => 0.0001]);
        $f->assignedUsers()->sync([$staff->id]);
        $p = PlaybookProblem::create(['title' => 'P ' . $tag, 'severity' => 'low', 'status' => 'open', 'created_by' => $ceo->id]);
        $p2 = PlaybookProblem::create(['title' => 'P2 ' . $tag, 'severity' => 'low', 'status' => 'open', 'created_by' => $ceo->id]);
        $ip = AllowedIp::create(['ip_address' => $tag === 'r' ? '203.0.113.1' : '203.0.113.2', 'created_by' => $ceo->id]);
        $role = (int) DB::table('roles')->insertGetId(['name' => 'Role ' . $tag, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        // Warm what a running server has cached (company rows, the page map).
        $this->get('/owner/users')->assertOk();
        $this->artisan('chatbot:forbeast-watch')->assertSuccessful();

        $steps = [
            'forbeast_watch' => fn () => $this->artisan('chatbot:forbeast-watch')->assertSuccessful(),
            'task_index' => fn () => $this->get('/task/index')->assertOk(),
            'team_tasks' => fn () => $this->get('/task/team-tasks')->assertOk(),
            'task_remarks' => fn () => $this->post('/task/update-creator-remarks', ['task_id' => $task, 'creator_remarks' => 'r'])->assertRedirect(),
            'task_team_update' => fn () => $this->post('/task/update-team-task', ['statuses' => [$task => 'completed']])->assertRedirect(),
            'checklist_index' => fn () => $this->get('/checklist')->assertOk(),
            'checklist_manage' => fn () => $this->get('/checklist/manage')->assertOk(),
            'checklist_history' => fn () => $this->get('/checklist/manage/history?task=' . $assigned->id)->assertOk(),
            'checklist_report' => fn () => $this->get('/checklist/report')->assertOk(),
            'checklist_report_past' => fn () => $this->get('/checklist/report?date=' . now()->subDay()->toDateString())->assertOk(),
            'checklist_range' => fn () => $this->get('/checklist/report?view=range')->assertOk(),
            'checklist_store' => fn () => $this->post('/checklist/tasks', ['title' => 'New ' . $tag, 'type' => 'note', 'assigned_users' => [$staff->id]])->assertRedirect(),
            'checklist_update' => fn () => $this->patch('/checklist/tasks/' . $open->id, ['title' => 'Open2 ' . $tag, 'type' => 'note', 'assigned_users' => [$staff->id]])->assertRedirect(),
            'checklist_bulk_type' => fn () => $this->post('/checklist/tasks/bulk-type', ['task_ids' => [$open->id], 'type' => 'photo'])->assertRedirect(),
            'checklist_bulk_assign' => fn () => $this->post('/checklist/tasks/bulk-assign', ['task_ids' => [$open->id], 'user_ids' => [$staff->id]])->assertRedirect(),
            'checklist_duplicate' => fn () => $this->post('/checklist/tasks/' . $open->id . '/duplicate')->assertRedirect(),
            'checklist_destroy' => fn () => $this->delete('/checklist/tasks/' . $gone->id)->assertRedirect(),
            'checklist_sub_logs' => fn () => $this->getJson('/checklist/submission/' . $sub->id . '/analysis-logs')->assertOk(),
            'checklist_sub_override' => fn () => $this->postJson('/checklist/submission/' . $sub->id . '/approval-override', ['verdict' => 'approved', 'reason' => 'ok'])->assertOk(),
            'followups_index' => fn () => $this->get('/checklist/ai-followups')->assertOk(),
            'followups_chat' => fn () => $this->postJson('/checklist/ai-followups/' . $f->id . '/chat')->assertStatus(409),
            'followups_reject' => fn () => $this->postJson('/checklist/ai-followups/' . $f->id . '/reject', ['note' => 'no'])->assertOk(),
            'playbook_index' => fn () => $this->get('/playbook')->assertOk(),
            'playbook_show' => fn () => $this->get('/playbook/' . $p->id)->assertOk(),
            'playbook_update' => fn () => $this->put('/playbook/' . $p->id, ['title' => 'P3 ' . $tag, 'severity' => 'low', 'status' => 'open'])->assertRedirect(),
            'playbook_recurrence' => fn () => $this->post('/playbook/' . $p->id . '/recurrence', ['occurred_at' => now()->toDateString()])->assertRedirect(),
            'playbook_destroy' => fn () => $this->delete('/playbook/' . $p2->id)->assertRedirect(),
            'ips_index' => fn () => $this->get('/allowed-ips')->assertOk(),
            'ips_store' => fn () => $this->post('/allowed-ips', ['ip_address' => $tag === 'r' ? '198.51.100.1' : '198.51.100.2'])->assertRedirect(),
            'ips_update' => fn () => $this->put('/allowed-ips/' . $ip->id, ['ip_address' => $tag === 'r' ? '203.0.113.3' : '203.0.113.4'])->assertRedirect(),
            'ips_destroy' => fn () => $this->delete('/allowed-ips/' . $ip->id)->assertRedirect(),
            'roles_index' => fn () => $this->get('/roles/index')->assertOk(),
            'roles_store' => fn () => $this->post('/roles/store', ['name' => 'Added ' . $tag])->assertRedirect(),
            'roles_update' => fn () => $this->post('/roles/update/' . $role, ['name' => 'Renamed ' . $tag])->assertRedirect(),
        ];
        $out = [];
        foreach ($steps as $name => $fn) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $fn();
            $out[$name] = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
        }

        return $out;
    }
}
