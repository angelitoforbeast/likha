<?php

namespace Tests\Feature\Company\Slice368cS3;

require_once __DIR__ . '/SliceS3TestCase.php';

use App\Models\AppSetting;
use App\Models\NightRunStep;
use App\Services\NightRunSummary;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Spec 368c, open item 6: night_run_steps is unique per (company, night_date, kind). */
class NightStepsCompanyTest extends SliceS3TestCase
{
    private const NIGHT = '2026-12-11';

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        Carbon::setTestNow(self::NIGHT . ' 01:00:00');
        AppSetting::set('night_macro_import_enabled', '1');
        $this->as('incepxion', fn () => AppSetting::set('night_macro_import_enabled', '1'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** [host_scope, kind] of every step of the night, whatever the company. */
    private function steps(): array
    {
        return DB::table('night_run_steps')->where('night_date', self::NIGHT)->orderBy('id')->get(['host_scope', 'kind'])
            ->map(fn ($s) => [$s->host_scope, $s->kind])->all();
    }

    public function test_S_368c_6_each_company_gets_its_own_step_per_night_and_kind_and_only_one(): void
    {
        $this->artisan('night:import macro 1')->assertSuccessful();
        $this->artisan('night:import macro 1 --company=incepxion')->assertSuccessful();
        $this->assertSame([[null, 'macro_import_1'], ['incepxion', 'macro_import_1']], $this->steps());

        // The second call of a night for the same company still does nothing (the unique key per company).
        $this->artisan('night:import macro 1')->assertSuccessful();
        $this->artisan('night:import macro 1 --company=incepxion')->assertSuccessful();
        $this->assertCount(2, $this->steps());
    }

    public function test_S_368c_6_the_unique_key_holds_per_company(): void
    {
        $row = ['night_date' => self::NIGHT, 'kind' => 'astra', 'state' => 'waiting', 'trigger' => 'schedule'];
        $this->assertSame(1, NightRunStep::insertOrIgnore($row));
        $this->assertSame(0, NightRunStep::insertOrIgnore($row));
        $this->assertSame(1, NightRunStep::insertOrIgnore($row + ['host_scope' => 'incepxion']));
        $this->assertSame(0, NightRunStep::insertOrIgnore($row + ['host_scope' => 'incepxion']));
    }

    public function test_S_368c_6_night_screens_show_the_companys_own_steps(): void
    {
        $base = ['night_date' => self::NIGHT, 'kind' => 'astra', 'state' => 'finished', 'trigger' => 'schedule', 'created_at' => now(), 'updated_at' => now()];
        $l = DB::table('night_run_steps')->insertGetId($base);
        $i = DB::table('night_run_steps')->insertGetId($base + ['host_scope' => 'incepxion']);

        $this->assertSame([$l], NightRunStep::pluck('id')->all());
        $this->assertSame([$i], $this->as('incepxion', fn () => NightRunStep::pluck('id')->all()));

        $astra = fn () => array_map(fn ($n) => $n['astra']['step_id'] ?? null, NightRunSummary::build(true)['nights']);
        $this->assertSame([$l], $this->as('likha', $astra));
        $this->assertSame([$i], $this->as('incepxion', $astra));

        $this->actingAs($this->userOf('likha'))->getJson("/encoder/checker_1/ai-checker/night/{$i}/rows")->assertNotFound();
        $this->actingAs($this->userOf('incepxion'))->getJson("/encoder/checker_1/ai-checker/night/{$i}/rows")->assertOk();
    }
}
