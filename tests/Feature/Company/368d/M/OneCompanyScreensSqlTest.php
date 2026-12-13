<?php

namespace Tests\Feature\Company\S368d\M;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d merge: with one company on the server the screens changed for the reviewer's rulings send the SQL they sent
 * before the change (fixture recorded on the merged slices A, B, C and D before these edits), with the company rows
 * switch off and on: the owner's Page Settings first save (ruling 2), /owner/nav-settings, /owner/access-report, the
 * task and everyday-task pickers and saves, the chat people list, a direct chat and a new group (ruling 3), and the
 * Check all queue (slice B open point 3).
 */
class OneCompanyScreensSqlTest extends JntCompanyTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-screens-sql.json';

    public function test_368d_m_one_company_the_sql_of_the_changed_screens_equals_the_merged_slices(): void
    {
        $out = [];
        foreach ([false, true] as $rows) {
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) PageSetting::create(['page_name' => 'Shop L', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
            Company::flush();
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured($rows ? 'r' : 'n');
        }

        if (getenv('S368D_M_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
    }

    /** @return array<string, array<int, string>> step => SQL */
    private function measured(string $tag): array
    {
        $staff = $this->signIn('likha', 'Data Encoder');
        $staff->employeeProfile()->update(['name' => 'Staff ' . $tag]);
        $this->signIn('likha');
        // Warm what a running server has cached (company rows, the page map).
        $this->get('/owner/users')->assertOk();
        $day = now()->setTimezone('Asia/Manila')->toDateString();
        DB::table('access_records')->insert(['user_id' => $staff->id, 'role' => 'Data Encoder', 'path_pattern' => '/p/' . $tag,
            'decision' => 'would_block', 'day' => $day, 'hits' => 1, 'last_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $steps = [
            'page_cell_new' => fn () => $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Shop New ' . $tag, 'provider' => 'botcake',
                'key' => 'flow.shipping', 'value' => '5501'])->assertOk(),
            'page_store_new' => fn () => $this->post('/chatblast/page-settings', ['page_name' => 'Shop Store ' . $tag, 'provider' => 'botcake',
                'key' => 'flow.shipping', 'value' => '5502'])->assertRedirect(),
            'nav_settings' => fn () => $this->get('/owner/nav-settings')->assertOk(),
            'access_report' => fn () => $this->get('/owner/access-report')->assertOk(),
            'task_form' => fn () => $this->get('/task/create')->assertOk(),
            'task_create' => fn () => $this->post('/task/create', ['name' => 'T ' . $tag, 'type' => 'daily', 'priority_score' => 50,
                'due_date' => '2026-12-13', 'target_users' => [$staff->id]])->assertRedirect(),
            'everyday_form' => fn () => $this->get('/task/create-everyday-task')->assertOk(),
            'everyday_create' => fn () => $this->post('/task/create-everyday-task', ['name' => 'E ' . $tag, 'type' => 'daily', 'priority_score' => 50,
                'target_users' => [$staff->id]])->assertRedirect(),
            'chat_people' => fn () => $this->getJson('/chat/people?q=staff')->assertOk(),
            'chat_direct' => fn () => $this->postJson('/chat/direct', ['user_id' => $staff->id])->assertOk(),
            'chat_group' => fn () => $this->postJson('/chat/groups', ['title' => 'G ' . $tag, 'user_ids' => [$staff->id]])->assertOk(),
            'check_all' => fn () => $this->postJson('/chatblast/page-settings/setup/check-all')->assertOk(),
            // Company::senders / foreignSenders and the sender scope (J&T mapping company, amendment C1 at merge).
            'senders' => function () use ($tag) {
                $this->senderOf('Shop L', 'Sender ' . $tag);
                Company::flush();
                DB::flushQueryLog();
                Company::senders('incepxion');
                Company::foreignSenders('likha');
                Company::senders('likha');
                Company::scope(DB::table('from_jnts'), 'sender', null, 'sender')->count();
                Company::scope(DB::table('from_jnts'), 'sender', 'incepxion', 'sender')->count();
            },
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
