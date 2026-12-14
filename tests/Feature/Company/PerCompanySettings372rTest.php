<?php

namespace Tests\Feature\Company;

use App\Http\Controllers\OwnerColumnSettingsController;
use App\Models\AppSetting;
use App\Services\AstraEncoder;
use App\Services\OrderEncode\Settings;
use App\Support\Company;
use App\Support\CompanySetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Spec 372r: breakdown_cols, breakdown_col_format, astra_encoder_api_key and order_encode_model_extract are per company.
 * The server's own company keeps reading and writing the plain key; another company reads and writes
 * `company.<co>.<key>`.
 */
class PerCompanySettings372rTest extends CompanyTestCase
{
    private const KEYS = ['breakdown_cols', 'breakdown_col_format', AstraEncoder::SETTING_KEY, Settings::MODEL_EXTRACT];

    private function value(string $key): ?string
    {
        return DB::table('app_settings')->where('key', $key)->value('value');
    }

    /** A breakdown column setting row as the settings page saves it (the controller writes through writeKey()). */
    private function saveBreakdown(string $key, string $json): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => CompanySetting::writeKey($key)], ['value' => $json, 'updated_at' => now(), 'created_at' => now()]);
    }

    private function cols(array $hidden): string
    {
        return json_encode(['order' => ['orders', 'date'], 'hidden' => $hidden]);
    }

    private function format(string $col): string
    {
        return json_encode(['groups' => [['cols' => [$col], 'rules' => [['op' => '>', 'value' => 5, 'bg' => '#ff0000']]]]]);
    }

    /** [hidden breakdown columns, breakdown columns with a format rule, the Astra key, the extract model] as the app reads them. */
    private function reads(): array
    {
        $c = app(OwnerColumnSettingsController::class);

        return [$c->loadConfig('breakdown')['hidden'] ?? null, array_keys($c->loadColFormat('breakdown')['byCol'] ?? []),
            AstraEncoder::apiKeyInfo()['source'] === 'settings' ? AstraEncoder::resolveApiKey() : null, app(Settings::class)->modelExtract()];
    }

    private function saveAll(string $hidden, string $col, string $astra, string $model): void
    {
        $this->saveBreakdown('breakdown_cols', $this->cols([$hidden]));
        $this->saveBreakdown('breakdown_col_format', $this->format($col));
        AstraEncoder::storeApiKey($astra);
        AppSetting::set(Settings::MODEL_EXTRACT, $model);
    }

    /** The company.* rows other than the seeded company rows (name, url, ref_prefix, active). */
    private function companyRows(): array
    {
        return array_values(array_filter(DB::table('app_settings')->where('key', 'like', 'company.%')->pluck('key')->all(),
            fn ($k) => !preg_match('/^company\.[a-z]+\.(name|url|ref_prefix|active)$/', $k)));
    }

    public function test_the_four_keys_are_per_company(): void
    {
        foreach (self::KEYS as $key) $this->assertTrue(CompanySetting::scoped($key), $key);
    }

    public function test_a_one_company_server_reads_and_writes_the_plain_keys_as_before(): void
    {
        $this->saveAll('price', 'orders', 'sk-home-1111', 'gpt-4.1-mini');

        foreach (self::KEYS as $key) $this->assertSame($key, CompanySetting::readKey($key), $key);
        $this->assertSame([], $this->companyRows());
        $this->assertSame('sk-home-1111', Crypt::decryptString($this->value(AstraEncoder::SETTING_KEY)));
        $this->assertSame('gpt-4.1-mini', $this->value(Settings::MODEL_EXTRACT));
        $this->assertSame($this->cols(['price']), $this->value('breakdown_cols'));
        $this->assertSame(['price'], $this->reads()[0]);
        $this->assertSame([['orders'], 'sk-home-1111', 'gpt-4.1-mini'], array_slice($this->reads(), 1));

        AstraEncoder::storeApiKey('');
        $this->assertNull($this->value(AstraEncoder::SETTING_KEY));
    }

    public function test_the_server_company_keeps_the_plain_keys_with_two_companies(): void
    {
        $this->twoCompanies();
        $this->saveAll('price', 'orders', 'sk-home-1111', 'gpt-4.1-mini');

        $this->assertSame([], $this->companyRows(), 'likha (the server company) writes no company.* row');
        foreach (self::KEYS as $key) $this->assertSame($key, CompanySetting::writeKey($key, 'likha'), $key);
        $this->assertSame([['price'], ['orders'], 'sk-home-1111', 'gpt-4.1-mini'], $this->reads());
    }

    public function test_a_second_company_reads_and_writes_its_own_rows(): void
    {
        $this->twoCompanies();
        $this->saveAll('price', 'orders', 'sk-home-1111', 'gpt-4.1-mini');
        Company::as('incepxion', fn () => $this->saveAll('promo', 'date', 'sk-inc-2222', 'gpt-4.1-nano'));

        // the plain rows are still the server company's
        $this->assertSame($this->cols(['price']), $this->value('breakdown_cols'));
        $this->assertSame($this->format('orders'), $this->value('breakdown_col_format'));
        $this->assertSame('sk-home-1111', Crypt::decryptString($this->value(AstraEncoder::SETTING_KEY)));
        $this->assertSame('gpt-4.1-mini', $this->value(Settings::MODEL_EXTRACT));
        // incepxion's are its own rows
        $this->assertSame($this->cols(['promo']), $this->value('company.incepxion.breakdown_cols'));
        $this->assertSame($this->format('date'), $this->value('company.incepxion.breakdown_col_format'));
        $this->assertSame('sk-inc-2222', Crypt::decryptString($this->value('company.incepxion.astra_encoder_api_key')));
        $this->assertSame('gpt-4.1-nano', $this->value('company.incepxion.order_encode_model_extract'));

        $this->assertSame([['promo'], ['date'], 'sk-inc-2222', 'gpt-4.1-nano'], Company::as('incepxion', fn () => $this->reads()));
        $this->assertSame([['price'], ['orders'], 'sk-home-1111', 'gpt-4.1-mini'], $this->reads());

        // clearing incepxion's Astra key deletes only its own row
        Company::as('incepxion', fn () => AstraEncoder::storeApiKey(''));
        $this->assertNull($this->value('company.incepxion.astra_encoder_api_key'));
        $this->assertSame('sk-home-1111', Crypt::decryptString($this->value(AstraEncoder::SETTING_KEY)));
    }

    /** A company moved in from its own server (the own-only row) never reads the server company's values. */
    public function test_a_moved_in_company_without_its_own_rows_does_not_see_the_server_company_s_values(): void
    {
        $this->twoCompanies();
        $this->saveAll('price', 'orders', 'sk-home-1111', 'gpt-4.1-mini');
        DB::table('app_settings')->insert(['key' => CompanySetting::ownOnlyKey('incepxion'), 'value' => '1']);

        [$hidden, $formatted, $astra, $model] = Company::as('incepxion', fn () => $this->reads());
        $this->assertNotContains('price', $hidden, 'the catalog default, not the server company\'s hidden list');
        $this->assertSame([], $formatted);
        $this->assertNull($astra);
        $this->assertSame('wala', Company::as('incepxion', fn () => AstraEncoder::apiKeyInfo()['source']));
        $this->assertSame(Settings::DEFAULT_EXTRACT, $model);
    }
}
