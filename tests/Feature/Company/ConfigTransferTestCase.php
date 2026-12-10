<?php

namespace Tests\Feature\Company;

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;

/** Spec 371: a company database with its own storage folder (the transfer folder lives under storage/app). */
abstract class ConfigTransferTestCase extends CompanyTestCase
{
    protected string $storage = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'company-transfer-test-' . bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->storage . '/app');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    protected function folder(): string
    {
        return $this->storage . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'company-transfer';
    }

    /**
     * Runs an artisan command; returns [exit code, output with \n line ends]. company:import-config gets the required
     * --sha256 of the file as it is now (as the deployer copies it from the export), unless the test passes its own
     * (`'--sha256' => null` leaves it out).
     */
    protected function run371(string $command, array $args = []): array
    {
        if ($command === 'company:import-config' && !array_key_exists('--sha256', $args) && is_file((string) ($args['file'] ?? ''))) {
            $args['--sha256'] = hash_file('sha256', $args['file']);
        }
        $code = Artisan::call($command, $args);

        return [$code, str_replace("\r\n", "\n", Artisan::output())];
    }

    /** The public key printed by company:transfer-key (the line after "Public key:"). */
    protected function publicKeyFrom(string $out): string
    {
        $this->assertMatchesRegularExpression('/^Public key: ([A-Za-z0-9+\/=]{44})$/m', $out);
        preg_match('/^Public key: ([A-Za-z0-9+\/=]{44})$/m', $out, $m);

        return $m[1];
    }

    /** Becomes another server: another APP_COMPANY and another (fake) app key. */
    protected function becomeServer(string $company, string $appKey): void
    {
        config(['company.default' => $company, 'app.key' => $appKey]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        \App\Support\Company::reset();
        \App\Support\Company::flush();
    }

    protected static function fakeAppKey(): string
    {
        return 'base64:' . base64_encode(Encrypter::generateKey('aes-256-cbc'));
    }
}
