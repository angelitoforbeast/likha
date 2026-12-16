<?php

namespace Tests\Feature\OrderEncode;

use App\Models\AppSetting;
use App\Models\OrderEncode;
use App\Services\OrderEncode\CompareSwitch;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Spec 399: the off switch of order-encode:compare and order-encode:compare-final (app_settings order_encode.compare_enabled). */
class CompareSwitchTest extends FinalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-23 12:00:00');
        $this->configurePage('shadow');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A shadow order past the 48-hour give-up: order-encode:compare marks it sheet_not_done without reading the sheet. */
    private function stale(): OrderEncode
    {
        $o = OrderEncode::create(['page' => self::PAGE, 'psid' => 7001, 'spreadsheet_id' => self::ORDERS, 'tab' => 'All Orders', 'row_number' => 9, 'mode' => 'shadow',
            'status' => 'done', 'input' => ['row' => []], 'outputs' => ['name' => 'Ana Cruz']]);
        $o->forceFill(['created_at' => now()->subHours(50)])->save();

        return $o;
    }

    /** @return array{0: int, 1: string, 2: array<int, string>} exit code, output, the SQL run */
    private function artisanRun(string $command, array $args = []): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $code = Artisan::call($command, $args);
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [$code, Artisan::output(), $sql];
    }

    public function test_S_399_1_default_on_both_commands_work_as_before(): void
    {
        $this->assertNull(AppSetting::where('key', CompareSwitch::KEY)->first());
        $this->assertTrue(CompareSwitch::enabled());
        $stale = $this->stale();
        $final = $this->encoded($this->macro());

        [$code, $out] = $this->artisanRun('order-encode:compare');
        $this->assertSame(0, $code);
        $this->assertStringNotContainsString(CompareSwitch::OFF_MESSAGE, $out);
        $this->assertSame('sheet_not_done', $stale->fresh()->compare_state);

        [$code, $out] = $this->artisanRun('order-encode:compare-final');
        $this->assertSame(0, $code);
        $this->assertStringNotContainsString(CompareSwitch::OFF_MESSAGE, $out);
        $this->assertSame('done', $final->fresh()->final_compare['state']);
    }

    public function test_S_399_1_on_after_off_works_as_before(): void
    {
        Artisan::call('order-encode:compare-switch', ['state' => 'off']);
        Artisan::call('order-encode:compare-switch', ['state' => 'on']);
        $stale = $this->stale();

        $this->artisanRun('order-encode:compare');
        $this->assertSame('sheet_not_done', $stale->fresh()->compare_state);
    }

    public function test_S_399_2_off_both_commands_exit_0_print_the_message_and_touch_no_order(): void
    {
        $stale = $this->stale();
        $final = $this->encoded($this->macro());
        Artisan::call('order-encode:compare-switch', ['state' => 'off']);

        foreach (['order-encode:compare', 'order-encode:compare-final'] as $command) {
            [$code, $out, $sql] = $this->artisanRun($command);
            $this->assertSame(0, $code, $command);
            $this->assertStringContainsString('Order encode compare is switched off.', $out, $command);
            $this->assertSame([], array_values(array_filter($sql, fn ($q) => str_contains($q, 'order_encodes'))), $command . ' ran an order_encodes query');
        }
        $this->assertNull($stale->fresh()->compare_state);
        $this->assertNull($final->fresh()->final_compare);
    }

    public function test_S_399_3_the_switch_flips_and_reports_the_state(): void
    {
        [$code, $out] = $this->artisanRun('order-encode:compare-switch', ['state' => 'status']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Order encode compare is on.', $out);
        $this->assertNull(AppSetting::where('key', CompareSwitch::KEY)->first(), 'status writes nothing');

        [$code, $out] = $this->artisanRun('order-encode:compare-switch', ['state' => 'OFF']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Order encode compare is off.', $out);
        $this->assertSame('0', AppSetting::where('key', CompareSwitch::KEY)->value('value'));
        $this->assertFalse(CompareSwitch::enabled());

        [, $out] = $this->artisanRun('order-encode:compare-switch', ['state' => 'status']);
        $this->assertStringContainsString('Order encode compare is off.', $out);

        [$code, $out] = $this->artisanRun('order-encode:compare-switch', ['state' => 'on']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Order encode compare is on.', $out);
        $this->assertSame('1', AppSetting::where('key', CompareSwitch::KEY)->value('value'));
        $this->assertSame(1, AppSetting::where('key', CompareSwitch::KEY)->count(), 'one row for the server');
        $this->assertTrue(CompareSwitch::enabled());
    }

    public function test_S_399_3_a_wrong_word_changes_nothing(): void
    {
        [$code, $out] = $this->artisanRun('order-encode:compare-switch', ['state' => 'maybe']);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Write on, off or status.', $out);
        $this->assertNull(AppSetting::where('key', CompareSwitch::KEY)->first());
    }
}
