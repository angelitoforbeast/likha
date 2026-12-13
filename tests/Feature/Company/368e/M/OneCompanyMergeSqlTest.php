<?php

namespace Tests\Feature\Company\S368e\M;

require_once dirname(__DIR__) . '/E2/SliceE2TestCase.php';

use App\Models\ChecklistTask;
use App\Models\PageSetting;
use App\Services\ChecklistBadge;
use App\Support\Company;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Company\S368e\E2\SliceE2TestCase;

/**
 * Spec 368e merge: with one company on the server the code changed at the merge sends the SQL it sent before (fixture
 * recorded on the merged slices E1 and E2, before these edits), with the company rows switch off and on: the AI
 * follow-ups inbox, settings save and the drafting run (off, and on with a late task), the checklist badge, the owner's
 * No company screen and the Page Settings grid.
 */
class OneCompanyMergeSqlTest extends SliceE2TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-merge-sql.json';

    public function test_368e_m_one_company_the_sql_of_the_merge_changes_equals_the_merged_slices(): void
    {
        Carbon::setTestNow('2026-11-18 16:00:00');
        Http::swap(new Factory(app('events')));
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['message' => 'Hi, by 5:00 PM.', 'deadline' => '17:00'])]]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10, 'total_tokens' => 20]])]);
        $out = [];
        foreach ([false, true] as $rows) {
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) PageSetting::create(['page_name' => 'Shop L', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
            // A page with a setting besides its company row (a page with only that row has no grid row since this merge).
            if ($rows) PageSetting::create(['page_name' => 'Shop L', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '1001', 'active' => true]);
            Company::flush();
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured($rows ? 'r' : 'n');
        }
        Carbon::setTestNow();

        if (getenv('S368E_M_RECORD_FIXTURE') === '1') {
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
        $t = ChecklistTask::create(['title' => 'Post ' . $tag, 'type' => 'any', 'is_active' => true, 'frequency' => 'daily',
            'deadline_time' => '15:30', 'submission_type' => 'individual']);
        DB::table('checklist_tasks')->where('id', $t->id)->update(['created_at' => '2026-11-01 08:00:00']);
        $t->assignedUsers()->sync([$staff->id]);
        $this->jnt('Sender ' . $tag, ['waybill_number' => 'WB' . $tag]);
        // Warm what a running server has cached (company rows, the page map).
        $this->get('/owner/users')->assertOk();

        $steps = [
            'followups_index' => fn () => $this->get('/checklist/ai-followups')->assertOk(),
            'followups_off' => fn () => $this->postJson('/checklist/ai-followups/settings', ['enabled' => false])->assertOk(),
            'run_off' => fn () => $this->artisan('checklist:ai-followups')->assertExitCode(0),
            'followups_on' => fn () => $this->postJson('/checklist/ai-followups/settings', ['enabled' => true])->assertOk(),
            'run_on' => fn () => $this->artisan('checklist:ai-followups')->assertExitCode(0),
            'badge' => fn () => ChecklistBadge::forUser($ceo->fresh()),
            'no_company' => fn () => $this->get('/owner/no-company')->assertOk(),
            'grid' => fn () => $this->get('/chatblast/page-settings')->assertOk(),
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
