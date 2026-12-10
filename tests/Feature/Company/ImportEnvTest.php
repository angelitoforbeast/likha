<?php

namespace Tests\Feature\Company;

use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Amendment 368-1: company:import-env copies this server's env values into the default company's rows. */
class ImportEnvTest extends CompanyTestCase
{
    private const SECRET = 'sk-test-not-real-7f3a';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.key' => self::SECRET, 'services.jnt.track_sync_auto' => true, 'services.telesms.url' => 'https://telesms.example.test',
            'mail.from.address' => 'shop@example.test', 'services.forbeast_site.key' => '', 'services.nexus.token' => null]);
    }

    private function companyRows(): array
    {
        return DB::table('app_settings')->where('key', 'like', 'company.likha.%')->whereNotIn('key', ['company.likha.name', 'company.likha.url', 'company.likha.ref_prefix'])
            ->orderBy('key')->pluck('value', 'key')->all();
    }

    public function test_S_368_1_dry_run_prints_names_and_states_only_and_writes_nothing(): void
    {
        $this->assertSame(0, Artisan::call('company:import-env', ['--dry-run' => true]));
        $out = str_replace("\r\n", "\n", Artisan::output());

        $this->assertStringContainsString('dry run: nothing is written', $out);
        $this->assertMatchesRegularExpression('/^OPENAI_API_KEY\s+company\.likha\.config\.services\.openai\.key\s+would set \(encrypted\)$/m', $out);
        $this->assertMatchesRegularExpression('/^MAIL_FROM_ADDRESS\s+company\.likha\.mail_from_address\s+would set$/m', $out);
        $this->assertMatchesRegularExpression('/^FORBEAST_SITE_KEY\s+\S+\s+skip \(empty\)$/m', $out);
        foreach ([self::SECRET, 'telesms.example.test', 'shop@example.test'] as $value) $this->assertStringNotContainsString($value, $out, 'never a value');
        $this->assertSame([], $this->companyRows());
    }

    public function test_S_368_1_import_writes_encrypted_secrets_once_and_is_idempotent(): void
    {
        $this->assertSame(0, Artisan::call('company:import-env'));
        $rows = $this->companyRows();
        $stored = $rows['company.likha.config.services.openai.key'];
        $this->assertStringNotContainsString(self::SECRET, $stored);
        $this->assertSame(self::SECRET, Crypt::decryptString($stored));
        $this->assertSame('https://telesms.example.test', $rows['company.likha.config.services.telesms.url']);
        $this->assertSame('1', $rows['company.likha.config.services.jnt.track_sync_auto']);
        $this->assertSame('shop@example.test', $rows['company.likha.mail_from_address']);
        $this->assertArrayNotHasKey('company.likha.config.services.forbeast_site.key', $rows, 'an empty value is skipped');
        $this->assertStringNotContainsString(self::SECRET, Artisan::output());

        $this->assertSame(0, Artisan::call('company:import-env'));
        $this->assertStringContainsString('set: 0,', Artisan::output(), 'a second run changes nothing');
        $this->assertSame($rows, $this->companyRows());
    }

    public function test_S_368_1_after_the_import_the_rows_give_the_same_values(): void
    {
        Artisan::call('company:import-env');
        config(['services.openai.key' => 'changed-env', 'services.jnt.track_sync_auto' => false]);
        Company::flush();
        $this->assertSame(self::SECRET, CompanyConfig::get('services.openai.key'), 'the row comes first');
        $this->assertTrue(CompanyConfig::get('services.jnt.track_sync_auto'));
    }

    public function test_S_368_1_an_unknown_app_company_imports_nothing(): void
    {
        config(['company.default' => 'acme']);
        $this->assertSame(1, Artisan::call('company:import-env'));
        $this->assertStringContainsString("APP_COMPANY 'acme' is not a company of the list", Artisan::output());
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'company.acme.%')->count());
    }

    public function test_S_368_1_the_import_command_is_not_in_the_deploy_or_the_schedule(): void
    {
        $this->assertStringNotContainsString('company:import-env', (string) file_get_contents(base_path('routes/console.php')));
        foreach (glob(base_path('*.sh')) ?: [] as $script) $this->assertStringNotContainsString('company:import-env', (string) file_get_contents($script), $script);
    }
}
