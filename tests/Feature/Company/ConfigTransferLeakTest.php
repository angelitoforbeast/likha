<?php

namespace Tests\Feature\Company;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * S-371.D: with known fake values, the output of the three commands (every success and error path, a forced database
 * error included) and the log never contain a value.
 */
class ConfigTransferLeakTest extends ConfigTransferTestCase
{
    private const FAKES = [
        'services.openai.key' => 'sk-fake-leak-371-openai',
        'services.openai.order_encode_key' => 'sk-fake-leak-371-encode',
        'jnt.credentials.secret' => 'jnt-fake-leak-371-secret',
        'services.telesms.url' => 'https://leak-371.fake.example.test',
        'services.telesms.order_feed_key' => 'feed-fake-leak-371',
        'services.meta_ads.app_secret' => 'meta-fake-leak-371',
        'jnt.sender.address' => 'Fake Street 371 Leaktown',
        'mail.from.address' => 'leak-371@fake.example.test',
    ];
    private const ROW_FAKE = 'nexus-fake-leak-371-row';

    private string $log = '';
    private string $all = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = $this->storage . DIRECTORY_SEPARATOR . 'leak.log';
        config(['logging.default' => 'single', 'logging.channels.single.path' => $this->log, 'logging.channels.single.level' => 'debug']);
        Log::forgetChannel('single');
        config(self::FAKES);
        $this->credential('likha', 'services.nexus.token', self::ROW_FAKE);
    }

    private function cmd(string $command, array $args = []): int
    {
        [$code, $out] = $this->run371($command, $args);
        $this->all .= "\n--- {$command}\n" . $out;

        return $code;
    }

    private function assertNoValue(): void
    {
        $log = is_file($this->log) ? (string) file_get_contents($this->log) : '';
        foreach ([...array_values(self::FAKES), self::ROW_FAKE, 'fake-leak-371', 'leak-371'] as $value) {
            $this->assertStringNotContainsString($value, $this->all, 'command output');
            $this->assertStringNotContainsString($value, $log, 'log');
        }
    }

    public function test_S_371_D_no_value_in_output_or_log_on_any_path(): void
    {
        $this->cmd('company:transfer-key');
        $this->cmd('company:transfer-key');
        $public = trim((string) file_get_contents($this->folder() . '/public.key'));

        // Sending server: success, a different --out, an unreadable row, and every refusal.
        $this->assertSame(0, $this->cmd('company:export-config', ['company' => 'likha', '--recipient' => $public]));
        $this->assertSame(0, $this->cmd('company:export-config', ['company' => 'likha', '--recipient' => $public, '--out' => $this->storage . '/b2.bundle']));
        DB::table('app_settings')->updateOrInsert(['key' => 'company.incepxion.config.services.openai.key'], ['value' => 'not-a-ciphertext']);
        \App\Support\Company::flush();
        $this->assertSame(1, $this->cmd('company:export-config', ['company' => 'incepxion', '--recipient' => $public]), 'nothing else to export');
        $this->assertSame(1, $this->cmd('company:export-config', ['company' => 'acme', '--recipient' => $public]));
        $this->assertSame(1, $this->cmd('company:export-config', ['company' => 'likha', '--recipient' => 'nope']));
        $bundle = $this->folder() . DIRECTORY_SEPARATOR . 'likha-config.bundle';
        $bytes = (string) file_get_contents($bundle);
        foreach ([...array_values(self::FAKES), self::ROW_FAKE] as $value) $this->assertStringNotContainsString($value, $bytes, 'bundle');

        // Receiving server: another company, another app key, no likha value rows yet.
        DB::table('app_settings')->where('key', 'like', 'company.likha.%')->whereNotIn('key', ['company.likha.name', 'company.likha.url', 'company.likha.ref_prefix'])->delete();
        $this->becomeServer('incepxion', self::fakeAppKey());
        $this->assertSame(0, $this->cmd('company:import-config', ['file' => $bundle, '--dry-run' => true]));
        $this->assertSame(1, $this->cmd('company:import-config', ['file' => $bundle, '--sha256' => str_repeat('a', 64)]));

        // A database error while writing: its SQL carries a value; only the class may be printed.
        DB::unprepared("CREATE TRIGGER no_insert_371 BEFORE INSERT ON app_settings BEGIN SELECT RAISE(ABORT, 'blocked'); END;");
        try {
            DB::table('app_settings')->insert(['key' => 'probe', 'value' => self::FAKES['services.telesms.url']]);
            $this->fail('the trigger must block inserts');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString(self::FAKES['services.telesms.url'], $e->getMessage(), 'the probe shows the danger is real');
        }
        $this->assertSame(1, $this->cmd('company:import-config', ['file' => $bundle]));
        $this->assertStringContainsString('Import failed (QueryException)', $this->all);
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'company.likha.config.%')->count(), 'rolled back');
        DB::unprepared('DROP TRIGGER no_insert_371');

        $this->assertSame(0, $this->cmd('company:import-config', ['file' => $bundle]));
        $this->assertSame(0, $this->cmd('company:import-config', ['file' => $bundle]));

        // A changed file, another key, and a bundle for an unlisted company.
        $copy = $this->storage . DIRECTORY_SEPARATOR . 'changed.bundle';
        $lines = explode("\n", $bytes);
        $box = base64_decode($lines[2]);
        $box[40] = chr(ord($box[40]) ^ 1);
        $lines[2] = base64_encode($box);
        file_put_contents($copy, implode("\n", $lines));
        $this->assertSame(1, $this->cmd('company:import-config', ['file' => $copy]));
        file_put_contents($copy, \App\Support\ConfigTransfer::seal('acme', self::FAKES, \App\Support\ConfigTransfer::publicKey()));
        $this->assertSame(1, $this->cmd('company:import-config', ['file' => $copy]));
        $this->cmd('company:transfer-key', ['--rotate' => true]);
        $this->assertSame(1, $this->cmd('company:import-config', ['file' => $bundle]));
        $this->cmd('company:transfer-key', ['--forget' => true]);
        $this->assertSame(1, $this->cmd('company:import-config', ['file' => $bundle]));

        $this->assertStringContainsString('OPENAI_API_KEY', $this->all, 'names are printed');
        $this->assertStringContainsString('COMPANY_CONFIG_DECRYPT', (string) @file_get_contents($this->log), 'the log was captured (the unreadable row)');
        $this->assertNoValue();
    }
}
