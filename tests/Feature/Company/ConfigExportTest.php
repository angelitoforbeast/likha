<?php

namespace Tests\Feature\Company;

use App\Support\CompanyConfig;
use App\Support\ConfigTransfer;

/** S-371.B: company:export-config seals the company's effective values for the receiving server's public key. */
class ConfigExportTest extends ConfigTransferTestCase
{
    private const ENV_ONLY = 'sk-fake-env-only-371a';
    private const ROW_SECRET = 'jnt-fake-row-secret-371b';
    private const ENV_UNDER_ROW = 'jnt-fake-env-under-row-371c';
    private const ROW_PLAIN = 'https://feed.fake-371.example.test';

    private string $public = '';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.openai.key' => self::ENV_ONLY,
            'jnt.credentials.api_key' => self::ENV_UNDER_ROW,
            'services.forbeast_site.key' => '',
            'services.nexus.token' => null,
        ]);
        $this->credential('likha', 'jnt.credentials.api_key', self::ROW_SECRET);
        $this->credential('likha', 'services.telesms.url', self::ROW_PLAIN);
        $this->public = $this->publicKeyFrom($this->run371('company:transfer-key')[1]);
    }

    private function bundlePath(string $slug = 'likha'): string
    {
        return $this->folder() . DIRECTORY_SEPARATOR . $slug . '-config.bundle';
    }

    /** Opens the bundle the way the receiving server does (the test plays both servers). */
    private function opened(string $slug = 'likha'): array
    {
        $pair = ConfigTransfer::keypair();

        return ConfigTransfer::open((string) file_get_contents($this->bundlePath($slug)), $pair);
    }

    public function test_S_371_B_env_only_and_row_values_are_included_rows_first(): void
    {
        [$code, $out] = $this->run371('company:export-config', ['company' => 'likha', '--recipient' => $this->public]);
        $this->assertSame(0, $code, $out);

        $payload = $this->opened();
        $this->assertSame('likha', $payload['company']);
        $values = $payload['values'];
        $this->assertSame(self::ENV_ONLY, $values['services.openai.key'], 'a value only in env is included');
        $this->assertSame(self::ROW_SECRET, $values['jnt.credentials.api_key'], 'a value in a row is included, and comes before env');
        $this->assertSame(self::ROW_PLAIN, $values['services.telesms.url']);
        $this->assertArrayNotHasKey('services.forbeast_site.key', $values, 'an empty value is left out');
        $this->assertArrayNotHasKey('services.nexus.token', $values);

        $this->assertMatchesRegularExpression('/^OPENAI_API_KEY\s+env$/m', $out);
        $this->assertMatchesRegularExpression('/^JNT_API_KEY\s+row$/m', $out);
        $this->assertMatchesRegularExpression('/^Included: ' . count($values) . ', empty: \d+, unreadable: 0$/m', $out);
    }

    public function test_S_371_B_only_moved_names_and_never_the_app_key(): void
    {
        $this->run371('company:export-config', ['company' => 'likha', '--recipient' => $this->public]);
        $values = $this->opened()['values'];
        $this->assertSame([], array_diff(array_keys($values), array_keys(CompanyConfig::MOVED)));
        $this->assertNotContains((string) config('app.key'), $values);
        $this->assertArrayNotHasKey('app.key', $values);
    }

    public function test_S_371_B_nothing_readable_in_the_bundle_file(): void
    {
        $this->run371('company:export-config', ['company' => 'likha', '--recipient' => $this->public]);
        $bytes = (string) file_get_contents($this->bundlePath());
        $values = $this->opened()['values'];
        $this->assertNotEmpty($values);
        // Every value long enough to mean something (a switch '0' or '1' matches any text by chance).
        $long = array_filter(array_values($values), fn (string $v) => strlen($v) >= 6);
        foreach ([...$long, self::ENV_ONLY, self::ROW_SECRET, self::ROW_PLAIN, 'fake-371'] as $value) {
            $this->assertStringNotContainsString($value, $bytes);
            $this->assertStringNotContainsString(base64_encode($value), $bytes);
        }
        foreach (array_keys($values) as $name) $this->assertStringNotContainsString($name, $bytes, 'not even the names');
    }

    public function test_S_371_B_prints_the_sha256_of_the_bundle_and_the_recipient_fingerprint(): void
    {
        $out = $this->run371('company:export-config', ['company' => 'likha', '--recipient' => $this->public])[1];
        $this->assertStringContainsString('sha256: ' . hash_file('sha256', $this->bundlePath()), $out);
        $this->assertStringContainsString('Recipient fingerprint: ' . ConfigTransfer::fingerprint(base64_decode($this->public)), $out);
    }

    public function test_S_371_B_out_writes_where_asked(): void
    {
        $out = $this->storage . DIRECTORY_SEPARATOR . 'elsewhere' . DIRECTORY_SEPARATOR . 'x.bundle';
        $this->assertSame(0, $this->run371('company:export-config', ['company' => 'likha', '--recipient' => $this->public, '--out' => $out])[0]);
        $this->assertFileExists($out);
        $this->assertFileDoesNotExist($this->bundlePath());
    }

    public function test_S_371_B_with_the_switch_off_the_default_company_exports_what_it_uses_today_env(): void
    {
        config(['company.rows' => false]);
        $this->run371('company:export-config', ['company' => 'likha', '--recipient' => $this->public]);
        $this->assertSame(self::ENV_UNDER_ROW, $this->opened()['values']['jnt.credentials.api_key']);
    }

    public function test_S_371_B_another_company_exports_only_its_own_rows_never_env(): void
    {
        $this->credential('incepxion', 'services.openai.key', 'sk-fake-other-company-371d');
        [$code, $out] = $this->run371('company:export-config', ['company' => 'incepxion', '--recipient' => $this->public]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(['services.openai.key' => 'sk-fake-other-company-371d'], $this->opened('incepxion')['values']);
    }

    public function test_S_371_B_an_unreadable_row_is_named_and_left_out(): void
    {
        \Illuminate\Support\Facades\DB::table('app_settings')->updateOrInsert(['key' => 'company.incepxion.config.services.openai.key'], ['value' => 'not-a-ciphertext']);
        $this->credential('incepxion', 'services.telesms.url', self::ROW_PLAIN);
        [$code, $out] = $this->run371('company:export-config', ['company' => 'incepxion', '--recipient' => $this->public]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^OPENAI_API_KEY\s+unreadable row, left out$/m', $out);
        $this->assertSame(['services.telesms.url' => self::ROW_PLAIN], $this->opened('incepxion')['values']);
    }

    public function test_S_371_B_refuses_an_unlisted_company_a_bad_recipient_and_nothing_to_export(): void
    {
        [$code, $out] = $this->run371('company:export-config', ['company' => 'acme', '--recipient' => $this->public]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("'acme' is not a company of the list", $out);

        foreach (['', 'not-a-key', base64_encode(random_bytes(31))] as $bad) {
            [$code, $out] = $this->run371('company:export-config', ['company' => 'likha', '--recipient' => $bad]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('not a public key printed by company:transfer-key', $out);
        }

        $this->companyRow('acme', 'name', 'Acme');
        [$code, $out] = $this->run371('company:export-config', ['company' => 'acme', '--recipient' => $this->public]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Nothing to export', $out);

        $this->assertSame(['keypair', 'public.key'], array_values(array_diff(scandir($this->folder()), ['.', '..'])), 'no bundle written');
    }
}
