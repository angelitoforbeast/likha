<?php

namespace Tests\Feature\NightRun;

use App\Models\MacroOutput;
use App\Services\AiCheckerRowRunner;
use App\Services\AstraEncoder;
use App\Services\MacroChecker;
use App\Services\OrderEncode\LiveOrder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Spec 347 sa tunay na AstraEncoder: ang code ng sariling check sa row, sa resulta at sa CXD; ang isang basa ng callback at ang
 * pagbabago ng staff bago at habang sumasagot ang AI; ang night job; at ang dry run na gaya ng ngayon. Fake ang OpenAI (bawat
 * takbo ay nagpapatunay na umabot ang sagot); gawa-gawa ang customer.
 */
class AstraOwnCheckRunTest extends NightAstraTestCase
{
    private const HOST = 'https://likhaaitech.com';
    private const PLACE = ['PROVINCE' => 'METRO-MANILA', 'CITY' => 'QUEZON-CITY', 'BARANGAY' => 'ALICIA'];
    private const ROW = ['FULL NAME' => 'Juan Dela Cruz', 'PHONE NUMBER' => '9171234567', 'ADDRESS' => '12 Sampaguita St'] + self::PLACE;
    private const TEXT = 'Juan Dela Cruz 09171234567 12 Sampaguita St';

    private static ?array $maps = null;

    private function maps(): array
    {
        return self::$maps ??= MacroChecker::loadAddressMaps();
    }

    /** Bagong peke ng OpenAI: ang sagot ni Astra, at ang $during habang "sumasagot" ito. */
    private function astraSays(string $brgy = 'Testing Uno', string $intent = 'order', ?callable $during = null): void
    {
        $answer = [
            'form' => ['name' => 'Juan Dela Cruz', 'phone' => '09171234567', 'brgy' => $brgy, 'city' => 'Quezon City', 'province' => 'Metro Manila'],
            'jnt' => ['province' => '', 'city' => '', 'barangay' => ''], 'intent' => $intent, 'issues' => [], 'needs_human' => true,
            'human_reason' => 'walang ganitong barangay sa list', 'confidence' => 'low', 'evidence' => '',
        ];
        Http::swap(new Factory(app('events')));
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/responses' => function () use ($answer, $during) {
            if ($during) $during();

            return Http::response(['id' => 'r1', 'output_text' => json_encode($answer), 'usage' => ['input_tokens' => 1000, 'output_tokens' => 100]]);
        }]);
    }

    private function testingUno(array $extra = []): MacroOutput
    {
        return $this->order($extra + ['APP SCRIPT CHECKER' => 'Barangay', 'all_user_input' => self::TEXT . ', Brgy Testing Uno, Quezon City, Metro Manila'] + self::ROW);
    }

    /** Isang takbo ni Astra; pinapatunayan na ang sagot ng peke ang nabasa ng pasya. */
    private function run1(MacroOutput $order, string $brgy = 'Testing Uno'): array
    {
        $result = (new AstraEncoder())->processRow($order->id, $this->maps(), self::HOST);
        $this->assertSame($brgy, $result['log']['form']['brgy'], 'the fake answer reached decide()');

        return $result;
    }

    /** @return array<int, string> ang mga basa ng callback habang $run */
    private function placeReads(callable $run): array
    {
        $reads = [];
        $on = true;
        DB::listen(function (QueryExecuted $q) use (&$reads, &$on) {
            if ($on && str_starts_with($q->sql, 'select') && str_contains($q->sql, '"macro_output"') && str_contains($q->sql, '"edited_barangay"')) $reads[] = $q->sql;
        });
        $run();
        $on = false;

        return $reads;
    }

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['old rules' => ['0'], 'new rules' => ['1'], 'web first' => ['2']];
    }

    /** @dataProvider modes */
    public function test_S_347_1_1_the_row_the_result_the_cxd_copy_and_the_message(string $mode): void
    {
        AstraEncoder::storeAddressRulesMode($mode);
        $this->astraSays();
        $order = $this->testingUno();

        $result = [];
        $reads = $this->placeReads(function () use ($order, &$result) { $result = $this->run1($order); });

        $row = $order->fresh();
        $this->assertSame(['Barangay', 'partial', 'Barangay', null], [$result['final_code'], $result['status'], $row->{'APP SCRIPT CHECKER'}, $row->STATUS]);
        $this->assertSame(self::PLACE, $row->only(array_keys(self::PLACE)));
        $this->assertSame('✅', $result['log']['passes'][0]['status_code'], 'the stored check of the row');
        $this->assertStringStartsWith('⚠ Barangay · ', $row->{'AI ANALYZE'});
        $this->assertStringContainsString('Check: ' . $row->{'AI ANALYZE'} . "\n---", $row->CXD);
        $this->assertStringNotContainsString('✅', (string) $result['message']);
        $this->assertStringContainsString('Barangay', (string) $result['message']);
        // Isang basa, sa primary key, ng mga kailangang column lang.
        $this->assertCount(1, $reads);
        $this->assertStringContainsString('"id" = ?', $reads[0]);
        foreach (['*', 'all_user_input', 'CXD', 'PHONE'] as $other) $this->assertStringNotContainsString($other, $reads[0]);
        Http::assertSentCount(1);
    }

    /** @return array<string, array{0: ?string}> */
    public static function oldCodes(): array
    {
        $out = [];
        foreach ([null, '', '✅', 'TO FIX', 'TO FIX - SHOP DETAILS', 'City', 'Barangay', 'Province', 'Full Address', 'Address Line', 'Barangay and Address Line', 'CANCEL?', 'INQUIRY?', 'anything'] as $code) {
            $out['before: ' . var_export($code, true)] = [$code];
        }

        return $out;
    }

    /** @dataProvider oldCodes */
    public function test_S_347_1_5_the_code_before_astra_does_not_matter_and_a_second_run_gives_the_same(?string $old): void
    {
        $this->astraSays();
        $order = $this->testingUno(['APP SCRIPT CHECKER' => $old]);
        foreach ([1, 2] as $n) {
            $this->assertSame('Barangay', $this->run1($order)['final_code'], 'run ' . $n);
            $this->assertSame('Barangay', $order->fresh()->{'APP SCRIPT CHECKER'}, 'run ' . $n);
        }
    }

    public function test_S_347_1_1_the_night_job_and_the_button_give_the_same_code(): void
    {
        $this->astraSays();
        $night = $this->testingUno();
        $this->runningStep([$night->id]);
        $row = $this->work($night->id);
        $this->assertSame(['done', 'Barangay', false], [$row->state, $row->code, (bool) $row->proceed]);
        $this->assertSame(['Barangay', null], [$night->fresh()->{'APP SCRIPT CHECKER'}, $night->fresh()->STATUS]);

        $button = $this->testingUno();
        $out = app(AiCheckerRowRunner::class)->run($button->id, 'astra', self::HOST, ['source' => 'single']);
        $this->assertSame(['Testing Uno', 'Barangay', 'Barangay'], [$out['result']['log']['form']['brgy'], $out['result']['final_code'], $out['payload']['row']['APP SCRIPT CHECKER']]);
        Http::assertSentCount(2);
    }

    /** @return array<string, array{0: array, 1: string}> ang pagbabago, ang code */
    public static function edits(): array
    {
        $log = fn (string $user, string $field) => ['HISTORICAL LOGS' => '2026-10-05 01:00:00|' . $user . '|' . $field . '|old|new'];

        return [
            'edited_province' => [['edited_province' => 1], 'TO FIX'],
            'edited_city' => [['edited_city' => 1], 'TO FIX'],
            'edited_barangay' => [['edited_barangay' => 1], 'TO FIX'],
            'a staff line for the province' => [$log('Ana Staff', 'PROVINCE'), 'TO FIX'],
            'a staff line for the city' => [$log('Ana Staff', 'CITY'), 'TO FIX'],
            'a staff line for the barangay' => [$log('Ana Staff', 'BARANGAY'), 'TO FIX'],
            'a line of the encode is not staff' => [$log(LiveOrder::USER, 'BARANGAY'), 'Barangay'],
            'a staff line for another field' => [$log('Ana Staff', 'ADDRESS'), 'Barangay'],
            'other edited flags' => [['edited_address' => 1, 'edited_full_name' => 1], 'Barangay'],
        ];
    }

    /** @dataProvider edits */
    public function test_S_347_2_4_staff_edits_before_the_ai_call_and_during_it(array $edit, string $code): void
    {
        $this->astraSays();
        $this->assertSame($code, $this->run1($this->testingUno($edit))['final_code'], 'before');

        $during = $this->testingUno();
        $this->astraSays(during: fn () => DB::table('macro_output')->where('id', $during->id)->update($edit));
        $this->assertSame($code, $this->run1($during)['final_code'], 'during');
    }

    public function test_S_347_2_4_a_place_value_that_changed_during_the_call_is_as_today(): void
    {
        foreach (['PROVINCE' => 'CEBU', 'CITY' => 'CALOOCAN-CITY', 'BARANGAY' => 'HOLY SPIRIT'] as $column => $value) {
            $order = $this->testingUno();
            $this->astraSays(during: fn () => DB::table('macro_output')->where('id', $order->id)->update([$column => $value]));

            $this->assertSame('TO FIX', $this->run1($order)['final_code'], $column);
            $this->assertSame($value, $order->fresh()->{$column}, 'the edit stays');
        }
    }

    public function test_S_347_2_4_a_row_that_is_gone_or_a_failed_read_is_as_today_with_a_log_without_customer_text(): void
    {
        $gone = $this->testingUno();
        $this->astraSays(during: fn () => DB::table('macro_output')->where('id', $gone->id)->delete());
        $this->assertSame('TO FIX', $this->run1($gone)['final_code'], 'gone');

        $order = $this->testingUno();
        $this->astraSays();
        $fail = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'select') && str_contains($sql, '"edited_barangay"')) throw new \RuntimeException('Testing Uno 09171234567');
        });
        $this->assertSame('TO FIX', $this->run1($order)['final_code'], 'failed read');
        $fail = false;

        $errors = array_values(array_filter((array) $this->logLines, fn ($l) => $l['level'] === 'error'));
        $this->assertCount(2, $errors);
        foreach ($errors as $error) {
            $text = json_encode($error, JSON_UNESCAPED_UNICODE);
            foreach (['Testing Uno', '09171234567', 'Juan', 'Sampaguita'] as $private) $this->assertStringNotContainsString($private, $text);
        }
    }

    public function test_S_347_2_4_rows_the_own_check_does_not_change_have_no_extra_read(): void
    {
        $cases = [
            'every part passes' => ['Holy Spirit', 'order', ['all_user_input' => self::TEXT . ', Brgy Holy Spirit, Quezon City']],
            'cancel' => ['Testing Uno', 'cancel', []],
            'no real address line' => ['Testing Uno', 'order', ['ADDRESS' => '']],
            'a bad place on the row' => ['Testing Uno', 'order', ['BARANGAY' => 'NOWHERE']],
        ];
        foreach ($cases as $name => [$brgy, $intent, $extra]) {
            $order = $this->testingUno($extra);
            $this->astraSays($brgy, $intent);
            $this->assertSame([], $this->placeReads(fn () => $this->run1($order, $brgy)), $name);
        }
    }

    public function test_S_347_2_5_the_dry_run_is_as_today_and_reads_nothing_more(): void
    {
        $order = $this->testingUno();
        $this->astraSays();
        foreach (['old', 'new'] as $rules) {
            $dry = [];
            $reads = $this->placeReads(function () use ($order, $rules, &$dry) { $dry = (new AstraEncoder())->dryRunRow($order, $this->maps(), self::HOST, $rules); });
            $this->assertSame(['TO FIX', []], [$dry['decision']['code'], $reads], $rules);
            $this->assertStringContainsString('walang ganitong barangay sa list', $dry['decision']['summary'], 'the fake answer reached decide()');
        }
        $this->assertSame('Barangay', $order->fresh()->{'APP SCRIPT CHECKER'}, 'nothing was written');
    }
}
