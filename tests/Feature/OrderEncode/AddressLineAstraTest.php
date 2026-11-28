<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\EncodeOrder;
use App\Jobs\RunEncodeAstra;
use App\Jobs\RunSpotAstra;
use App\Models\AppSetting;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\OrderEncode\Runner;
use App\Services\OrderEncode\Settings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 322 slice S-322.4 (si Astra ay lumalaktaw sa row na Address Line lang ang mali) sa encode, at S-322.6.4 (ang backtest
 * command). Ang night run, ang mga button at ang pasya ni Astra ay nasa NightRun\AddressLineWritersTest.
 */
class AddressLineAstraTest extends AddressLineTestCase
{
    private const NOTE = 'Astra: skipped (only the address line is wrong: Astra fixes places, not the street line)';

    /** Upload → Encode order (Astra on) → End, at ang encode job. */
    private function flowEncode(): OrderEncode
    {
        $graph = $this->graph(['n2' => ['upload_macro', $this->uploadConfig()], 'n5' => ['encode_macro', ['astra' => true]], 'n3' => ['end']],
            [['n1', 'next', 'n2'], ['n2', 'next', 'n5'], ['n5', 'next', 'n3']]);
        $this->fields()->set('CXD', self::FORM);
        $this->go($graph);
        foreach (Queue::pushed(EncodeOrder::class) as $job) $job->handle(app(Runner::class));

        return OrderEncode::where('status', 'done')->sole();
    }

    public function test_S_322_4_1_the_encode_step_does_not_queue_astra_for_only_the_address_line_and_says_why(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false)]);

        $o = $this->flowEncode();

        $this->assertSame('Address Line', MacroOutput::sole()->{'APP SCRIPT CHECKER'});
        Queue::assertNotPushed(RunEncodeAstra::class);
        $this->assertContains(self::NOTE, $o->input['live_notes'] ?? []);
    }

    public function test_S_322_4_1_a_live_order_does_not_queue_spot_astra_for_only_the_address_line_and_says_why(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false)]);

        $o = $this->liveOrder(self::FORM, [4 => 'order po']);

        Queue::assertNotPushed(RunSpotAstra::class);
        $this->assertContains(self::NOTE, $o->input['live_notes'] ?? []);
        $this->assertNotSame('queued', $o->input['astra']['status'] ?? null);
    }

    public function test_S_322_4_3_a_barangay_and_address_line_row_still_gets_astra_for_the_barangay(): void
    {
        $this->lineModel('live');
        $this->strong([self::line('', false)], ['verify' => ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]]);

        $this->liveOrder($this->details('Nowhere'), [4 => 'order po']);
        $this->assertSame('Barangay and Address Line', MacroOutput::sole()->{'APP SCRIPT CHECKER'});
        Queue::assertPushed(RunSpotAstra::class);

        MacroOutput::query()->delete();
        OrderEncode::query()->delete();
        $this->strong([self::line('', false)], ['verify' => ['province_ok' => true, 'city_ok' => true, 'barangay_ok' => false]]);
        $graph = $this->graph(['n2' => ['upload_macro', $this->uploadConfig()], 'n5' => ['encode_macro', ['astra' => true]], 'n3' => ['end']],
            [['n1', 'next', 'n2'], ['n2', 'next', 'n5'], ['n5', 'next', 'n3']]);
        $this->fields(self::PSID + 5)->set('CXD', $this->details('Nowhere'));
        $this->go($graph, 'order po', '2026-10-23 10:15', null, false, self::PSID + 5);
        foreach (Queue::pushed(EncodeOrder::class) as $job) if (OrderEncode::find($job->orderEncodeId)?->status === 'queued') $job->handle(app(Runner::class));
        $this->assertSame('Barangay and Address Line', MacroOutput::sole()->{'APP SCRIPT CHECKER'});
        Queue::assertPushed(RunEncodeAstra::class);
    }

    public function test_S_322_4_6_with_the_kill_switch_off_nothing_else_changes_for_these_rows(): void
    {
        $this->lineModel('live');
        AppSetting::set(Settings::SPOT_ASTRA, 'off');
        $this->strong([self::line('', false)]);

        $o = $this->liveOrder(self::FORM, [4 => 'order po']);

        $row = MacroOutput::sole();
        $this->assertSame([null, 'Address Line', ''], [$row->STATUS, $row->{'APP SCRIPT CHECKER'}, (string) $row->ADDRESS]);
        Queue::assertNotPushed(RunSpotAstra::class);
        $this->assertContains('address hold: no address question sequence set, left for staff', $o->input['live_notes'] ?? [], 'the address question still runs');
    }

    // ---- S-322.6.4 backtest -----------------------------------------------------------------------------------------

    public function test_S_322_6_4_the_backtest_prints_old_and_new_lines_codes_counts_and_cost_and_writes_nothing(): void
    {
        $place = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'BUNGAD', 'STATUS' => 'PROCEED', 'APP SCRIPT CHECKER' => '✅'];
        $a = $this->existing($place + ['ts_date' => '2026-10-20', 'ADDRESS' => 'Old Line 1', 'all_user_input' => "order po\nPurok 2 malapit sa chapel", 'CXD' => self::FORM]);
        $b = $this->existing($place + ['ts_date' => '2026-10-21', 'ADDRESS' => 'Old Line 2', 'all_user_input' => 'order po Bungad', 'CXD' => self::FORM, 'PHONE NUMBER' => '9181112222']);
        $this->existing($place + ['ts_date' => '2026-10-25', 'ADDRESS' => 'Too new', 'all_user_input' => 'order po']);
        $this->strong([self::line('Purok 2, near chapel'), self::line('', false, 'purok/kalye o landmark')]);
        $before = DB::table('macro_output')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $settings = DB::table('app_settings')->count();

        $exit = Artisan::call('order-encode:address-line-backtest', ['--limit' => 10, '--from' => '2026-10-20', '--to' => '2026-10-21']);
        $out = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertCount(2, $this->strongCalls);
        $this->assertStringContainsString('Old Line 1', $out);
        $this->assertStringContainsString('Purok 2, near chapel', $out);
        $this->assertStringContainsString('Old Line 2', $out);
        $this->assertStringNotContainsString('Too new', $out);
        $this->assertMatchesRegularExpression('/#' . $a->id . '\b.*complete=yes.*code=✅/u', $out);
        $this->assertMatchesRegularExpression('/#' . $b->id . '\b.*complete=no.*code=Address Line/u', $out);
        $this->assertStringContainsString('orders 2, complete 1, not complete 1, failed 0', $out);
        // 2 tawag × (900 in, 120 out) sa presyo ng gpt-6-astra (10 / 50 kada 1M token) = 0.03
        $this->assertStringContainsString('cost $0.0300', $out);
        $this->assertSame($before, DB::table('macro_output')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'writes nothing');
        $this->assertSame(0, OrderEncode::count());
        $this->assertSame($settings, DB::table('app_settings')->count());
    }

    public function test_S_322_6_4_the_backtest_limit_is_respected(): void
    {
        foreach ([1, 2, 3] as $i) $this->existing(['ts_date' => '2026-10-20', 'ADDRESS' => 'Old ' . $i, 'all_user_input' => 'order po ' . $i, 'PHONE NUMBER' => '91811122' . $i . $i]);
        $this->strong([self::line('Purok 2')]);

        Artisan::call('order-encode:address-line-backtest', ['--limit' => 2, '--from' => '2026-10-20', '--to' => '2026-10-20']);

        $this->assertCount(2, $this->strongCalls);
    }
}
