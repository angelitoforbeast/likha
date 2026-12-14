<?php

namespace Tests\Feature\CompanyMove;

use App\Models\AppSetting;
use App\Services\AstraEncoder;
use App\Services\OrderEncode\Settings;
use App\Support\Company;
use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Copier;
use App\Support\CompanyMove\Specials;
use Illuminate\Support\Facades\Crypt;

/**
 * Spec 372r: the four settings the first production --plan found only on the source (breakdown_cols,
 * breakdown_col_format, astra_encoder_api_key, order_encode_model_extract) are per company. The plan no longer refuses
 * them, and setup writes Likha's values as `company.likha.<key>` (the Astra key encrypted again with this server's key),
 * so Likha reads exactly its own values here and Incepxion's reads do not change.
 */
class PerCompanySettings372rTest extends MoveTestCase
{
    private const COLS = '{"order":["orders","date"],"hidden":["price"]}';

    private const FORMAT = '{"groups":[{"cols":["orders"],"rules":[{"op":">","value":5,"bg":"#ff0000"}]}]}';

    private function likhaSettings(): void
    {
        $this->user($this->src(), 1, 'owner@likha.test');
        $this->user($this->tgt(), 1, 'owner@incepxion.test');
        $this->setting($this->src(), 'breakdown_cols', self::COLS);
        $this->setting($this->src(), 'breakdown_col_format', self::FORMAT);
        $this->setting($this->src(), AstraEncoder::SETTING_KEY, $this->sourceEncrypt('sk-likha-astra-9876'));
        $this->setting($this->src(), Settings::MODEL_EXTRACT, 'gpt-4.1-mini');
    }

    private function plan(): array
    {
        return (new Specials(new Context('likha'), new Copier(new Context('likha'))))->settingsPlan();
    }

    public function test_the_plan_no_longer_refuses_the_four_source_only_keys(): void
    {
        $this->likhaSettings();

        $plan = $this->plan();
        $this->assertSame([], $plan['blockers']);
        $written = array_column($plan['writes'], 0);
        foreach (['breakdown_cols', 'breakdown_col_format', 'astra_encoder_api_key', 'order_encode_model_extract'] as $key) {
            $this->assertContains('company.likha.' . $key, $written, $key);
            $this->assertNotContains($key, $written, "$key: the plain key stays the target company's");
        }
        $out = str_replace("\r", '', $this->moveOutput(['--plan' => true]));
        $this->assertStringNotContainsString('is only in the source', $out);
    }

    public function test_a_source_only_key_that_is_not_marked_still_refuses(): void
    {
        $this->setting($this->src(), 'some_unmarked_switch', '1');
        $this->assertContains('app_settings some_unmarked_switch is only in the source: mark it company or target in database/company_move/settings.php', $this->plan()['blockers']);
    }

    public function test_setup_writes_likha_s_values_as_its_own_rows_and_reencrypts_the_astra_key(): void
    {
        $this->likhaSettings();
        $this->setting($this->tgt(), Settings::MODEL_EXTRACT, 'gpt-4o'); // Incepxion's own value stays

        $this->assertSame(0, $this->move(['--phase' => 'setup']));
        Company::flush();

        $this->assertSame(self::COLS, $this->targetValue('company.likha.breakdown_cols'));
        $this->assertSame(self::FORMAT, $this->targetValue('company.likha.breakdown_col_format'));
        $this->assertSame('gpt-4.1-mini', $this->targetValue('company.likha.order_encode_model_extract'));
        $stored = $this->targetValue('company.likha.astra_encoder_api_key');
        $this->assertNotNull($stored);
        $this->assertNotSame($this->src()->table('app_settings')->where('key', AstraEncoder::SETTING_KEY)->value('value'), $stored);
        $this->assertSame('sk-likha-astra-9876', Crypt::decryptString($stored), 'encrypted again with this server\'s key');

        // the plain keys are untouched: none was on the target, Incepxion's model stays
        foreach (['breakdown_cols', 'breakdown_col_format', AstraEncoder::SETTING_KEY] as $key) $this->assertNull($this->targetValue($key), $key);
        $this->assertSame('gpt-4o', $this->targetValue(Settings::MODEL_EXTRACT));

        // Likha reads exactly its own values; Incepxion (this server's company) reads as before
        $this->assertSame(['sk-likha-astra-9876', 'gpt-4.1-mini'], Company::as('likha', fn () => [AstraEncoder::resolveApiKey(), app(Settings::class)->modelExtract()]));
        $this->assertSame(self::COLS, Company::as('likha', fn () => AppSetting::get('breakdown_cols')));
        $this->assertSame('gpt-4o', app(Settings::class)->modelExtract());
        $this->assertNotSame('settings', AstraEncoder::apiKeyInfo()['source'], 'Incepxion never reads Likha\'s key');
        $this->assertNull(AppSetting::get('breakdown_cols'));

        // a second setup writes nothing new
        $count = $this->tgt()->table('app_settings')->count();
        $this->assertSame(0, $this->move(['--phase' => 'setup']));
        $this->assertSame($count, $this->tgt()->table('app_settings')->count());
        $this->assertSame('sk-likha-astra-9876', Crypt::decryptString($this->targetValue('company.likha.astra_encoder_api_key')));
    }
}
