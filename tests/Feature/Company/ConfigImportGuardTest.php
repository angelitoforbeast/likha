<?php

namespace Tests\Feature\Company;

use App\Support\Company;
use App\Support\CompanyTransfer\SourceAppKey;
use App\Support\ConfigTransfer;
use Illuminate\Support\Facades\DB;

/**
 * Security review of 371: the receiving server never starts serving a company because its credentials arrived
 * (served guard), never overwrites its own company by accident (--own), keeps rows the bundle does not carry and says so,
 * prints a cleaned made_at, stores the source app key only after the rows are committed, and rewrites files owner-only.
 */
class ConfigImportGuardTest extends ConfigTransferTestCase
{
    private const SECRET = 'sk-fake-guard-371h';
    private const KEPT = 'nexus-fake-kept-371i';

    private string $bundle = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.key' => self::SECRET, 'services.nexus.token' => null]);
        $public = $this->publicKeyFrom($this->run371('company:transfer-key')[1]);
        [$code, $out] = $this->run371('company:export-config', ['company' => 'likha', '--recipient' => $public, '--with-app-key' => true]);
        $this->assertSame(0, $code, $out);
        $this->bundle = $this->folder() . DIRECTORY_SEPARATOR . 'likha-config.bundle';
        DB::table('app_settings')->where('key', 'like', 'company.likha.%')->whereNotIn('key', ['company.likha.name', 'company.likha.url', 'company.likha.ref_prefix'])->delete();
        $this->becomeServer('incepxion', self::fakeAppKey());
    }

    private function likhaConfigCount(): int
    {
        return DB::table('app_settings')->where('key', 'like', 'company.likha.config.%')->count();
    }

    /** A bundle sealed for this server's key with a hand-made payload. */
    private function handMade(array $payload): void
    {
        $box = sodium_crypto_box_seal(json_encode($payload), ConfigTransfer::publicKey());
        file_put_contents($this->bundle, ConfigTransfer::HEADER . "\nrecipient " . ConfigTransfer::fingerprint(ConfigTransfer::publicKey()) . "\n" . base64_encode($box) . "\n");
    }

    public function test_review_2_a_company_served_here_is_refused_unless_allow_served(): void
    {
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle, '--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^Served on this server: incepxion \(one company\)$/m', $out, 'the run order reads this line before the import');

        $this->pageOf('Shop L', 'likha');
        Company::flush();
        foreach ([['--dry-run' => true], []] as $extra) {
            [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle] + $extra);
            $this->assertSame(1, $code, $out);
            $this->assertMatchesRegularExpression('/^Served on this server: incepxion, likha$/m', $out);
            $this->assertStringContainsString("'likha' is served on this server (pages or users assigned to it)", $out);
        }
        $this->assertSame(0, $this->likhaConfigCount(), 'nothing written');
        $this->assertNull(SourceAppKey::for('likha'));

        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle, '--allow-served' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertGreaterThan(0, $this->likhaConfigCount());
    }

    public function test_review_3_a_bundle_for_this_servers_own_company_needs_own(): void
    {
        $this->handMade(['v' => 1, 'company' => 'incepxion', 'made_at' => '2026-12-11T10:00:00+08:00', 'values' => ['services.openai.key' => self::SECRET]]);
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("'incepxion' is this server's own company; add --own", $out);
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'company.incepxion.config.%')->count());

        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle, '--own' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(1, DB::table('app_settings')->where('key', 'like', 'company.incepxion.config.%')->count());
    }

    public function test_review_6_a_row_not_in_the_bundle_is_kept_and_listed(): void
    {
        $this->credential('likha', 'services.nexus.token', self::KEPT);
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle, '--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/^NEXUS_API_TOKEN\s+company\.likha\.config\.services\.nexus\.token\s+kept, not in bundle$/m', $out);
        $this->assertMatchesRegularExpression('/^would set: \d+, same: 0, skip: 0, kept \(not in bundle\): 1$/m', $out);

        $this->assertSame(0, $this->run371('company:import-config', ['file' => $this->bundle])[0]);
        $stored = DB::table('app_settings')->where('key', 'company.likha.config.services.nexus.token')->value('value');
        $this->assertSame(self::KEPT, \Illuminate\Support\Facades\Crypt::decryptString($stored), 'not cleared');
        $this->assertStringNotContainsString(self::KEPT, $out);
    }

    public function test_review_7_made_at_is_cleaned_before_printing(): void
    {
        $this->handMade(['v' => 1, 'company' => 'likha', 'made_at' => "2026-12-11\e[31m <b>" . self::SECRET, 'values' => ['services.openai.key' => self::SECRET]]);
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle, '--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString("\e", $out);
        $this->assertStringNotContainsString('<b>', $out);
        $this->assertMatchesRegularExpression('/^Company: likha, bundle made [A-Za-z0-9._:+?-]+ \(dry run/m', $out);
    }

    public function test_review_4_the_key_file_is_written_after_the_rows_commit_and_a_file_error_says_so(): void
    {
        // A folder where the key file goes: the rows commit, the file cannot be written.
        mkdir($this->folder() . DIRECTORY_SEPARATOR . 'source-app-key-likha');
        [$code, $out] = $this->run371('company:import-config', ['file' => $this->bundle]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('The rows were written; the source app key file could not be written', $out);
        $this->assertGreaterThan(0, $this->likhaConfigCount(), 'the rows stay');
        $this->assertNull(SourceAppKey::for('likha'));
    }

    public function test_review_5_a_rewrite_replaces_the_file_owner_only_and_leaves_no_temp_file(): void
    {
        $path = $this->folder() . DIRECTORY_SEPARATOR . 'source-app-key-likha';
        file_put_contents($path, "old\n");
        @chmod($path, 0644);
        SourceAppKey::store('likha', 'base64:new-fake-key');
        $this->assertSame('base64:new-fake-key', SourceAppKey::for('likha'));
        $this->assertSame(['keypair', 'likha-config.bundle', 'public.key', 'source-app-key-likha'],
            array_values(array_diff(scandir($this->folder()), ['.', '..'])), 'no temp file left');
        if (DIRECTORY_SEPARATOR !== '\\') {
            clearstatcache();
            $this->assertSame('600', substr(sprintf('%o', fileperms($path)), -3), 'a 0644 file becomes 0600');
        }
    }
}
