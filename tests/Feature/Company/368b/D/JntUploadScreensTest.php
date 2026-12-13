<?php

namespace Tests\Feature\Company\Slice368bD;

use App\Support\Company;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/JntCompanyTestCase.php';

/** 368b slice D: J&T uploads (v1, v2, data, coverage, pipeline) show only the user's company. */
class JntUploadScreensTest extends JntCompanyTestCase
{
    private int $userL;
    private int $userI;
    private int $runL;
    private int $runI;
    private int $logL;
    private int $logI;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->userL = (int) $this->signIn('likha')->id;
        $this->userI = (int) $this->signIn('incepxion')->id;
        foreach (['L' => $this->userL, 'I' => $this->userI] as $k => $uid) {
            $this->{'run' . $k} = (int) DB::table('bulk_upload_runs')->insertGetId(['type' => 'jnt_v2', 'user_id' => $uid,
                'status' => 'done', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
            $this->{'log' . $k} = (int) DB::table('upload_logs')->insertGetId(['type' => 'jnt', 'path' => "p$k", 'original_name' => "f$k.csv",
                'user_id' => $uid, 'status' => 'done', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']
                + ($k === 'I' ? ['host_scope' => 'incepxion'] : [])); // spec 368c (#7): an upload log carries its company
        }
        foreach (['from_jnts_2', 'from_jnts_2_staging', 'from_jnts_2_winners'] as $t) {
            foreach (['Sender L' => 'V2L', 'Sender I' => 'V2I'] as $sender => $wb) {
                $row = ['bulk_run_id' => $this->runL, 'upload_log_id' => 1, 'waybill_number' => $wb, 'sender' => $sender, 'status' => 'Delivered', 'submission_time' => '2026-12-01 10:00:00'] + $this->hostOf($sender);
                DB::table($t)->insert(array_intersect_key($row, array_flip(\Illuminate\Support\Facades\Schema::getColumnListing($t))));
            }
        }
    }

    public function test_S_368b_1_upload_lists_show_only_the_users_company(): void
    {
        $this->signIn('incepxion');
        $r = $this->get('/jnt_upload')->assertOk();
        $this->assertSame([$this->logI], $r->viewData('recentUploads')->pluck('id')->all());
        $this->assertSame([$this->logI], array_column($this->getJson('/jnt_upload/history')->assertOk()->json('rows'), 'id'));

        $r = $this->get('/jnt_upload_v2')->assertOk();
        $this->assertSame([$this->runI], $r->viewData('recentRuns')->pluck('id')->all());
        $r = $this->get('/jnt_upload_v2/history')->assertOk();
        $this->assertSame([$this->runI], collect($r->viewData('runs')->items())->pluck('id')->all());

        $this->assertSame(['V2I'], array_column($this->getJson('/jnt_upload_v2/data/query')->assertOk()->json('rows'), 'waybill_number'));
        $r = $this->get('/jnt_upload_v2/data')->assertOk();
        $this->assertSame(['Sender I'], $r->viewData('distinct')['senders']);
        $r = $this->get('/jnt_upload_v2/coverage?year=2026')->assertOk();
        $this->assertSame(1, $r->viewData('daysWithData'));

        foreach (['staging', 'winners', 'final'] as $t) {
            $j = $this->getJson('/jnt_upload_v2/pipeline/data/' . $t)->assertOk()->json();
            $this->assertSame(1, $j['count'], $t);
            $this->assertSame(['V2I'], array_column($j['rows'], 'waybill_number'), $t);
        }

        // The default company's cached values are kept apart from another company's.
        $this->signIn('likha');
        $this->assertSame(['Sender L'], $this->get('/jnt_upload_v2/data')->assertOk()->viewData('distinct')['senders']);
    }

    public function test_S_368b_2_another_companys_upload_or_run_is_404(): void
    {
        $this->signIn('incepxion');
        $this->getJson('/jnt_upload/status/' . $this->logL)->assertNotFound();
        $this->getJson('/jnt_upload/status/' . $this->logI)->assertOk();
        $this->getJson('/jnt_upload_v2/status/' . $this->runL)->assertNotFound();
        $this->get('/jnt_upload_v2/history/' . $this->runL)->assertNotFound();
        $this->postJson('/jnt_upload_v2/cancel/' . $this->runL)->assertNotFound();
        $this->postJson('/jnt_upload_v2/run/' . $this->runL . '/start-merge')->assertNotFound();
        $this->postJson('/jnt_upload_v2/run/' . $this->runL . '/pause')->assertNotFound();
        $this->postJson('/jnt_upload_v2/run/' . $this->runL . '/resume')->assertNotFound();
        $this->postJson('/jnt_upload_v2/run/' . $this->runL . '/request-cancel')->assertNotFound();
        $this->postJson('/jnt_upload_v2/start', ['run_id' => $this->runL, 'log_ids' => [1]])->assertNotFound();
        $this->assertSame('done', DB::table('bulk_upload_runs')->where('id', $this->runL)->value('status'));
        $this->getJson('/jnt_upload_v2/status/' . $this->runI)->assertOk();
    }

    public function test_S_368b_4_one_company_adds_no_sql(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->signIn('likha');
        DB::enableQueryLog();
        $this->get('/jnt_upload')->assertOk();
        $this->get('/jnt_upload_v2')->assertOk();
        $this->get('/jnt_upload_v2/history')->assertOk();
        $this->getJson('/jnt_upload_v2/data/query')->assertOk();
        $this->getJson('/jnt_upload_v2/status/' . $this->runI)->assertOk();
        $this->getJson('/jnt_upload_v2/pipeline/data/final')->assertOk();
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringContainsString('from "upload_logs" where "type" = ? order by', $sql);
        $this->assertStringContainsString('from "bulk_upload_runs" where "type" = ? order by', $sql);
        $this->assertStringNotContainsString('LOWER(TRIM(COALESCE(', $sql);
        $this->assertStringNotContainsString('select "id" from "users"', $sql);
    }
}
