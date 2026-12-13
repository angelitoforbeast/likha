<?php

namespace Tests\Feature\Company\Slice368bB;

require_once __DIR__ . '/SliceBTestCase.php';

use App\Services\OrderEncode\ForbeastOrders;
use App\Services\OrderEncode\ImportShadow;
use App\Services\OrderEncode\TelesmsOrders;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/** Spec 368b slice B, S-368b.3: the order commands and loops of a run for one company never read or write another company's rows. */
class BackgroundWorkTest extends SliceBTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    private function encode(string $page, array $over = []): int
    {
        return (int) DB::table('order_encodes')->insertGetId($over + [
            'page' => $page, 'psid' => 1, 'spreadsheet_id' => 'S', 'tab' => 'T', 'row_number' => random_int(1, 1000000), 'input' => '{}',
            'mode' => 'shadow', 'status' => 'done', 'macro_output_id' => $this->order($page, ['APP SCRIPT CHECKER' => 'OK', 'PROVINCE' => 'CEBU']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_compare_final_compares_only_the_orders_of_the_company_it_runs_for(): void
    {
        $l = $this->encode(self::L, ['mode' => 'import', 'outputs' => '{}']);
        $i = $this->encode(self::I, ['mode' => 'import', 'outputs' => '{}']);
        $done = fn (int $id) => DB::table('order_encodes')->where('id', $id)->value('final_compare') !== null;

        $this->artisan('order-encode:compare-final')->assertSuccessful();
        $this->assertTrue($done($l));
        $this->assertFalse($done($i));

        $this->artisan('order-encode:compare-final --company=incepxion')->assertSuccessful();
        $this->assertTrue($done($i));
    }

    public function test_phone_fix_and_placeholder_check_touch_only_the_company_they_run_for(): void
    {
        $l = $this->order(self::L, ['PHONE NUMBER' => '09171234567']);
        $i = $this->order(self::I, ['PHONE NUMBER' => '09181234567']);

        $this->artisan('orders:phone-ten-digits --apply --company=incepxion')->assertSuccessful();
        $this->assertSame('09171234567', $this->row($l)->{'PHONE NUMBER'});
        $this->assertSame('9181234567', $this->row($i)->{'PHONE NUMBER'});

        $this->order(self::L, ['fb_name' => 'Facebook User', 'FULL NAME' => 'Ana ' . self::L]);
        $this->order(self::I, ['fb_name' => 'Facebook User', 'FULL NAME' => 'Ana ' . self::I]);
        $this->artisan('orders:placeholder-mixups --from=2026-12-10 --to=2026-12-10')->expectsOutputToContain('Placeholder rows checked: 1')->assertSuccessful();
    }

    public function test_forbeast_probe_telesms_recheck_and_import_cap_keep_to_the_company(): void
    {
        $this->encode(self::L, ['forbeast_state' => ForbeastOrders::PAUSED, 'forbeast' => json_encode(['gateway' => 'forbeast'])]);
        $i = $this->encode(self::I, ['forbeast_state' => ForbeastOrders::PAUSED, 'forbeast' => json_encode(['gateway' => 'forbeast'])]);
        $paused = (new \ReflectionMethod(ForbeastOrders::class, 'paused'))->getClosure();
        $this->assertSame([$i], Company::as('incepxion', fn () => $paused('forbeast')->pluck('id')->all()));
        $this->assertCount(1, Company::as('likha', fn () => $paused('forbeast')->get()));

        foreach ([self::L, self::I] as $page) {
            DB::table('macro_output_telesms')->insert(['macro_output_id' => $this->order($page), 'state' => TelesmsOrders::INVALID_PHONE, 'ts_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()->subDays(2)]);
        }
        $this->assertSame(1, Company::as('likha', fn () => app(TelesmsOrders::class)->recheckSkipped(24, false))['found']);
        $this->assertSame(1, Company::as('incepxion', fn () => app(TelesmsOrders::class)->recheckSkipped(24, false))['found']);
        DB::table('macro_output_telesms')->update(['state' => TelesmsOrders::GAVE_UP]);
        $problems = Company::as('incepxion', fn () => TelesmsOrders::problems(3));
        $this->assertSame([self::I], array_column($problems, 'page'));

        $this->encode(self::I, ['mode' => ImportShadow::MODE]);
        $this->assertSame(0, Company::as('likha', fn () => app(ImportShadow::class)->encodedToday()));
        $this->assertSame(1, Company::as('incepxion', fn () => app(ImportShadow::class)->encodedToday()));
    }
}
