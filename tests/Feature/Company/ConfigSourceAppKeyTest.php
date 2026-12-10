<?php

namespace Tests\Feature\Company;

use App\Support\CompanyTransfer\SourceAppKey;
use App\Support\ConfigTransfer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Amendment 371-1: `company:export-config --with-app-key` seals the sending server's app key too; the receiving server
 * keeps it only as storage/app/company-transfer/source-app-key-<slug> (0600), read by SourceAppKey::for() for the
 * data move (spec 372), never in env, the database, output or logs, and never as its own app key.
 */
class ConfigSourceAppKeyTest extends ConfigTransferTestCase
{
    private string $senderKey = '';
    private string $receiverKey = '';
    private string $bundle = '';
    private string $log = '';
    private string $all = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = $this->storage . DIRECTORY_SEPARATOR . 'key.log';
        config(['logging.default' => 'single', 'logging.channels.single.path' => $this->log, 'logging.channels.single.level' => 'debug']);
        Log::forgetChannel('single');
        config(['services.openai.key' => 'sk-fake-371-1-openai']);

        $this->senderKey = self::fakeAppKey();
        $this->receiverKey = self::fakeAppKey();
        $this->becomeServer('likha', $this->senderKey);
        $this->bundle = $this->folder() . DIRECTORY_SEPARATOR . 'likha-config.bundle';
    }

    private function cmd(string $command, array $args = []): array
    {
        [$code, $out] = $this->run371($command, $args);
        $this->all .= "\n--- {$command}\n" . $out;

        return [$code, $out];
    }

    /** Receiving server's key pair; the sending server's export (with or without its app key); then the receiver. */
    private function exportAndBecomeReceiver(bool $withKey = true): void
    {
        $public = $this->publicKeyFrom($this->cmd('company:transfer-key')[1]);
        $args = ['company' => 'likha', '--recipient' => $public] + ($withKey ? ['--with-app-key' => true] : []);
        [$code, $out] = $this->cmd('company:export-config', $args);
        $this->assertSame(0, $code, $out);
        $this->becomeServer('incepxion', $this->receiverKey);
    }

    private function assertKeyNowhere(): void
    {
        $raw = substr($this->senderKey, strlen('base64:'));
        $log = is_file($this->log) ? (string) file_get_contents($this->log) : '';
        foreach ([$this->senderKey, $raw, bin2hex((string) base64_decode($raw))] as $form) {
            $this->assertStringNotContainsString($form, $this->all, 'output');
            $this->assertStringNotContainsString($form, $log, 'log');
            if (is_file($this->bundle)) $this->assertStringNotContainsString($form, (string) file_get_contents($this->bundle), 'bundle bytes');
            $this->assertSame(0, DB::table('app_settings')->where('value', 'like', '%' . $form . '%')->count(), 'database');
        }
    }

    public function test_S_371_1_the_app_key_is_sealed_in_the_bundle_never_in_clear(): void
    {
        $public = $this->publicKeyFrom($this->cmd('company:transfer-key')[1]);
        [$code, $out] = $this->cmd('company:export-config', ['company' => 'likha', '--recipient' => $public, '--with-app-key' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^App key: included \(sealed\)$/m', $out);

        $payload = ConfigTransfer::open((string) file_get_contents($this->bundle), ConfigTransfer::keypair());
        $this->assertSame($this->senderKey, $payload['app_key']);
        $this->assertArrayNotHasKey('app.key', $payload['values'], 'not one of the values');
        $this->assertKeyNowhere();
    }

    public function test_S_371_1_without_the_flag_the_bundle_has_no_app_key_and_the_import_writes_no_file(): void
    {
        $this->exportAndBecomeReceiver(false);
        $this->assertArrayNotHasKey('app_key', ConfigTransfer::open((string) file_get_contents($this->bundle), ConfigTransfer::keypair()));
        $this->assertSame(0, $this->cmd('company:import-config', ['file' => $this->bundle])[0]);
        $this->assertNull(SourceAppKey::for('likha'));
        $this->assertFileDoesNotExist($this->folder() . '/source-app-key-likha');
    }

    public function test_S_371_1_import_keeps_the_source_key_only_in_its_file_and_never_uses_it(): void
    {
        $this->exportAndBecomeReceiver();

        [$code, $out] = $this->cmd('company:import-config', ['file' => $this->bundle, '--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^Source app key\s+storage\/app\/company-transfer\/source-app-key-likha\s+would store$/m', $out);
        $this->assertNull(SourceAppKey::for('likha'), 'a dry run writes nothing');

        [$code, $out] = $this->cmd('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^Source app key\s+\S+\s+stored$/m', $out);
        $this->assertSame($this->senderKey, SourceAppKey::for('likha'));
        $this->assertSame($this->receiverKey, config('app.key'), 'never this server\'s own app key');
        $this->assertSame('sk-fake-371-1-openai', \Illuminate\Support\Facades\Crypt::decryptString(
            (string) DB::table('app_settings')->where('key', 'company.likha.config.services.openai.key')->value('value')), 'rows use this server\'s key');
        if (DIRECTORY_SEPARATOR !== '\\') {
            clearstatcache();
            $this->assertSame('600', substr(sprintf('%o', fileperms($this->folder() . '/source-app-key-likha')), -3));
        }

        [, $out] = $this->cmd('company:import-config', ['file' => $this->bundle]);
        $this->assertMatchesRegularExpression('/^Source app key\s+\S+\s+same$/m', $out, 'safe to run twice');
        $this->assertKeyNowhere();
    }

    public function test_S_371_1_a_refused_import_stores_no_key(): void
    {
        $this->exportAndBecomeReceiver();
        [$code] = $this->cmd('company:import-config', ['file' => $this->bundle, '--sha256' => str_repeat('b', 64)]);
        $this->assertSame(1, $code);
        $this->assertNull(SourceAppKey::for('likha'));

        DB::unprepared("CREATE TRIGGER no_insert_371_1 BEFORE INSERT ON app_settings BEGIN SELECT RAISE(ABORT, 'blocked'); END;");
        $this->assertSame(1, $this->cmd('company:import-config', ['file' => $this->bundle])[0]);
        DB::unprepared('DROP TRIGGER no_insert_371_1');
        $this->assertNull(SourceAppKey::for('likha'), 'rows and key file go together');
        $this->assertKeyNowhere();
    }

    public function test_S_371_1_forget_removes_the_key_file(): void
    {
        $this->exportAndBecomeReceiver();
        $this->cmd('company:import-config', ['file' => $this->bundle]);
        $this->assertNotNull(SourceAppKey::for('likha'));

        [$code, $out] = $this->cmd('company:transfer-key', ['--forget' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Deleted 4 files', $out, 'key pair, public key, bundle, source app key');
        $this->assertNull(SourceAppKey::for('likha'));
        $this->assertKeyNowhere();
    }

    public function test_S_371_1_the_reader(): void
    {
        $this->assertNull(SourceAppKey::for('likha'));
        $this->assertNull(SourceAppKey::for('../keypair'), 'only a company slug');
        $this->assertNull(SourceAppKey::for(''));
        SourceAppKey::store('likha', $this->senderKey);
        $this->assertSame($this->senderKey, SourceAppKey::for('likha'));
        $this->assertNull(SourceAppKey::for('incepxion'));
        $this->assertTrue(SourceAppKey::forget('likha'));
        $this->assertFalse(SourceAppKey::forget('likha'));
        $this->assertNull(SourceAppKey::for('likha'));
    }
}
