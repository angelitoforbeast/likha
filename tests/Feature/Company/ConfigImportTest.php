<?php

namespace Tests\Feature\Company;

use App\Support\Company;
use App\Support\CompanyConfig;
use App\Support\ConfigTransfer;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * S-371.C: company:import-config on the receiving server. The test plays both servers in one database: the sending
 * server (likha, phpunit's app key) exports, its likha rows are then removed (the receiver's database has none), and the
 * process becomes the receiving server (incepxion, another fake app key).
 */
class ConfigImportTest extends ConfigTransferTestCase
{
    private const SECRET = 'sk-fake-import-371e';
    private const ROW_SECRET = 'jnt-fake-import-row-371f';
    private const PLAIN = 'https://telesms.fake-371.example.test';

    private string $senderKey = '';
    private string $receiverKey = '';
    private string $public = '';
    private string $bundle = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.key' => self::SECRET, 'services.telesms.url' => self::PLAIN, 'mail.from.address' => 'shop@fake-371.example.test']);
        $this->credential('likha', 'jnt.credentials.api_key', self::ROW_SECRET);
        $this->senderKey = (string) config('app.key');
        $this->receiverKey = self::fakeAppKey();

        // Receiving server: the key pair. Sending server: the bundle.
        $this->public = $this->publicKeyFrom($this->run371('company:transfer-key')[1]);
        [$code, $out] = $this->run371('company:export-config', ['company' => 'likha', '--recipient' => $this->public]);
        $this->assertSame(0, $code, $out);
        $this->bundle = $this->folder() . DIRECTORY_SEPARATOR . 'likha-config.bundle';

        DB::table('app_settings')->where('key', 'like', 'company.likha.%')->whereNotIn('key', ['company.likha.name', 'company.likha.url', 'company.likha.ref_prefix'])->delete();
        config(['services.openai.key' => 'sk-receiver-own-env', 'services.telesms.url' => null, 'mail.from.address' => 'receiver@example.test']);
        $this->becomeServer('incepxion', $this->receiverKey);
    }

    /** The likha value rows (not the list rows) on the receiving server. */
    private function likhaRows(): array
    {
        return DB::table('app_settings')->where('key', 'like', 'company.likha.%')->whereNotIn('key', ['company.likha.name', 'company.likha.url', 'company.likha.ref_prefix'])
            ->orderBy('key')->pluck('value', 'key')->all();
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame([], $this->likhaRows(), 'nothing written');
    }

    public function test_S_371_C_dry_run_lists_names_and_states_and_writes_nothing(): void
    {
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle, '--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('dry run: nothing is written', $out);
        $this->assertMatchesRegularExpression('/^OPENAI_API_KEY\s+company\.likha\.config\.services\.openai\.key\s+would set \(encrypted\)$/m', $out);
        $this->assertMatchesRegularExpression('/^JNT_API_KEY\s+company\.likha\.config\.jnt\.credentials\.api_key\s+would set \(encrypted\)$/m', $out);
        $this->assertMatchesRegularExpression('/^MAIL_FROM_ADDRESS\s+company\.likha\.mail_from_address\s+would set$/m', $out);
        $this->assertStringContainsString('sha256: ' . hash_file('sha256', $this->bundle), $out);
        $this->assertNothingWritten();
    }

    public function test_S_371_C_import_writes_rows_encrypted_with_this_servers_key_and_is_safe_twice(): void
    {
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(0, $code, $out);
        $rows = $this->likhaRows();

        $stored = $rows['company.likha.config.services.openai.key'];
        $this->assertStringNotContainsString(self::SECRET, $stored);
        $this->assertSame(self::SECRET, Crypt::decryptString($stored), 'opens with the receiving server\'s app key');
        $this->assertSame(self::ROW_SECRET, Crypt::decryptString($rows['company.likha.config.jnt.credentials.api_key']));
        try {
            (new Encrypter(base64_decode(substr($this->senderKey, 7)), 'aes-256-cbc'))->decryptString($stored);
            $this->fail('the sending server\'s app key must not open the receiver\'s rows');
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
        }
        $this->assertSame(self::PLAIN, $rows['company.likha.config.services.telesms.url'], 'a plain setting is stored as it is');
        $this->assertSame('shop@fake-371.example.test', $rows['company.likha.mail_from_address']);

        Company::flush();
        $this->assertSame(self::SECRET, CompanyConfig::get('services.openai.key', null, 'likha'), 'the receiving server reads likha\'s own key');
        $this->assertSame('sk-receiver-own-env', CompanyConfig::get('services.openai.key', null, 'incepxion'), 'its own company is untouched');

        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^set: 0, same: ' . count($rows) . ', skip: 0, kept \(not in bundle\): 0$/m', $out, 'a second run changes nothing');
        $this->assertSame($rows, $this->likhaRows());
    }

    public function test_S_371_C_a_different_existing_row_is_replaced(): void
    {
        $this->credential('likha', 'services.openai.key', 'sk-fake-old-371g');
        $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(self::SECRET, Crypt::decryptString($this->likhaRows()['company.likha.config.services.openai.key']));
    }

    public function test_S_371_C_a_bundle_for_another_key_is_refused_and_nothing_written(): void
    {
        $this->run371('company:transfer-key', ['--rotate' => true]);
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('made for another transfer key', $out);
        $this->assertNothingWritten();

        // The clear recipient line changed to this key's fingerprint: the box still does not open.
        $lines = explode("\n", (string) file_get_contents($this->bundle));
        $lines[1] = 'recipient ' . ConfigTransfer::fingerprint(ConfigTransfer::publicKey());
        file_put_contents($this->bundle, implode("\n", $lines));
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('the file was changed or damaged', $out);
        $this->assertNothingWritten();
    }

    public function test_S_371_C_a_tampered_bundle_is_refused_and_nothing_written(): void
    {
        $lines = explode("\n", (string) file_get_contents($this->bundle));
        $box = base64_decode($lines[2]);
        $box[60] = chr(ord($box[60]) ^ 1);
        $lines[2] = base64_encode($box);
        file_put_contents($this->bundle, implode("\n", $lines));

        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('the file was changed or damaged', $out);
        $this->assertNothingWritten();

        file_put_contents($this->bundle, "not a bundle\n");
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not a company config bundle', $out);
        $this->assertNothingWritten();
    }

    public function test_S_371_C_a_company_not_in_the_list_is_refused(): void
    {
        file_put_contents($this->bundle, ConfigTransfer::seal('acme', ['services.openai.key' => self::SECRET], ConfigTransfer::publicKey()));
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("'acme' is not a company of the list", $out);
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'company.acme.%')->count());
    }

    public function test_S_371_C_an_unknown_name_is_skipped_never_written(): void
    {
        file_put_contents($this->bundle, ConfigTransfer::seal('likha', ['app.key' => 'base64:fakefakefake', 'services.openai.key' => self::SECRET], ConfigTransfer::publicKey()));
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^app\.key\s+skip \(unknown name\)$/m', $out);
        $this->assertSame(['company.likha.config.services.openai.key'], array_keys($this->likhaRows()));
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', '%app.key%')->count());
    }

    public function test_S_371_C_the_sha256_is_required(): void
    {
        foreach ([null, '', 'abc', str_repeat('g', 64)] as $given) {
            [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle, '--sha256' => $given]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('--sha256 is required', $out);
        }
        [$code] = $this->run371('company:import-config', ['file' => $this->bundle, '--dry-run' => true, '--sha256' => null]);
        $this->assertSame(1, $code, 'a dry run too');
        $this->assertNothingWritten();
    }

    public function test_S_371_C_the_sha256_check_refuses_a_different_file(): void
    {
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle, '--sha256' => str_repeat('0', 64)]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('sha256 differs', $out);
        $this->assertNothingWritten();

        $this->assertSame(0, $this->run371('company:import-config', ['file' => $this->bundle, '--sha256' => strtoupper(hash_file('sha256', $this->bundle))])[0]);
        $this->assertNotSame([], $this->likhaRows());
    }

    public function test_S_371_C_no_key_pair_or_no_file_is_refused(): void
    {
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle . '.missing', '--sha256' => hash_file('sha256', $this->bundle)]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No bundle file', $out);

        $copy = $this->storage . DIRECTORY_SEPARATOR . 'copy.bundle';
        copy($this->bundle, $copy);
        $this->run371('company:transfer-key', ['--forget' => true]);
        [$code, $out] = $this->run371('company:import-config', ['file' => $copy]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No transfer key on this server', $out);
        $this->assertNothingWritten();
    }
}
