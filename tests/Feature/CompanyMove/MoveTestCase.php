<?php

namespace Tests\Feature\CompanyMove;

use App\Support\Company;
use App\Support\CompanyMove\SourceAppKey;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Spec 372: two test databases, both built from every migration that runs on sqlite (the MySQL-only data fixes are
 * skipped, as in the 368 smoke test): `source` (the moved company's database, likha) and the default connection (the
 * target, Incepxion's database: APP_COMPANY incepxion). The migrated database is built once per test process run and
 * copied for each test.
 */
abstract class MoveTestCase extends TestCase
{
    protected string $sourceFile;

    protected string $targetFile;

    protected string $keyFile;

    /** The source server's own APP_KEY (different from the target's, so encrypted values must be re-encrypted). */
    protected string $sourceKey;

    protected const OFFSET = 1000000000;

    protected function setUp(): void
    {
        parent::setUp();
        $template = self::template();
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'likha-372-' . getmypid() . '-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0700, true);
        $this->sourceFile = $dir . DIRECTORY_SEPARATOR . 'source.sqlite';
        $this->targetFile = $dir . DIRECTORY_SEPARATOR . 'target.sqlite';
        copy($template, $this->sourceFile);
        copy($template, $this->targetFile);

        config([
            'database.connections.sqlite.database' => $this->targetFile,
            'database.connections.source' => ['driver' => 'sqlite', 'database' => $this->sourceFile, 'prefix' => '', 'foreign_key_constraints' => true],
            'company.default' => 'incepxion',
            'company.rows' => true,
            'company_move.offset' => self::OFFSET,
            'company_move.batch' => 3,
            'company_move.headroom_min' => 100,
            'company_move.scan_cache_minutes' => 0, // tests change page rows between runs; ScanCacheTest turns it on
            'company_move.checksum_dir' => $dir . DIRECTORY_SEPARATOR . 'sums',
        ]);
        DB::purge('sqlite');
        DB::purge('source');
        DB::setDefaultConnection('sqlite');

        $this->sourceKey = 'base64:' . base64_encode(Encrypter::generateKey((string) config('app.cipher')));
        // the file spec 371 delivers: storage/app/company-transfer/source-app-key-<slug>
        $this->app->useStoragePath($dir . DIRECTORY_SEPARATOR . 'storage');
        @mkdir(storage_path('app/company-transfer'), 0700, true);
        $this->keyFile = storage_path('app/company-transfer/source-app-key-likha');
        file_put_contents($this->keyFile, $this->sourceKey . "\n");
        @chmod($this->keyFile, 0600);
        SourceAppKey::flush('likha');
        DB::table('app_settings')->insert(['key' => 'company_move.is_copy', 'value' => '1']);
        \App\Support\CompanyMove\MovedOrders::flush();
        \App\Support\CompanyMove\Copier::$sleeper = function (float $s) {
            $this->slept[] = $s;
        };
        \App\Support\CompanyMove\AssignedPages::flush();
        Company::flush();
    }

    /** @var array<int, float> pauses the copy asked for */
    protected array $slept = [];

    protected function page(\Illuminate\Database\Connection $db, string $page, string $provider, string $key, ?string $value, array $extra = []): int
    {
        return (int) $db->table('page_settings')->insertGetId(['page_name' => $page, 'provider' => $provider, 'key' => $key, 'value' => $value,
            'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()] + $extra);
    }

    protected function setting(\Illuminate\Database\Connection $db, string $key, ?string $value): void
    {
        $db->table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The settings that differ in the template on both sides are none; the moved-company rows of the target. */
    protected function targetValue(string $key): ?string
    {
        return $this->tgt()->table('app_settings')->where('key', $key)->value('value');
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        DB::disconnect('source');
        foreach ([$this->sourceFile, $this->targetFile, $this->keyFile] as $f) @unlink($f);
        $dir = dirname($this->sourceFile);
        foreach (glob($dir . DIRECTORY_SEPARATOR . 'sums' . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
        @rmdir($dir . DIRECTORY_SEPARATOR . 'sums');
        foreach (['storage/app/company-transfer', 'storage/app', 'storage'] as $d) @rmdir($dir . DIRECTORY_SEPARATOR . $d);
        @rmdir($dir);
        SourceAppKey::flush('likha');
        \App\Support\CompanyMove\Copier::$sleeper = null;
        \App\Support\CompanyMove\Freeze::$writeAccessReader = null;
        \App\Support\CompanyMove\Checksums::$gitPath = null;
        \App\Support\CompanyMove\MovedOrders::flush();
        \App\Support\CompanyMove\SharedChannels::flush();
        \App\Support\CompanyMove\AssignedPages::flush();
        parent::tearDown();
    }

    /** The migrated sqlite database, built once (a lock keeps parallel test processes from building it twice). */
    protected static function template(): string
    {
        $files = glob(base_path('database/migrations/*.php'));
        $sig = md5(implode('|', array_map(fn ($f) => basename($f) . ':' . filemtime($f), $files)));
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'likha-372-template-' . $sig . '.sqlite';
        if (is_file($path)) return $path;
        $lock = fopen($path . '.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            if (is_file($path)) return $path;
            $tmp = $path . '.' . getmypid() . '.tmp';
            @unlink($tmp);
            touch($tmp);
            config(['database.connections.template372' => ['driver' => 'sqlite', 'database' => $tmp, 'prefix' => '', 'foreign_key_constraints' => true]]);
            $before = DB::getDefaultConnection();
            DB::setDefaultConnection('template372');
            $migrator = app('migrator');
            $migrator->setConnection('template372');
            if (!$migrator->repositoryExists()) $migrator->getRepository()->createRepository();
            foreach ($files as $file) {
                try {
                    $migrator->run([$file]);
                } catch (\Throwable) {
                    // MySQL-only statements (data fixes, MODIFY, information_schema)
                }
            }
            DB::disconnect('template372');
            DB::setDefaultConnection($before);
            $migrator->setConnection($before);
            rename($tmp, $path);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $path;
    }

    protected function src(): \Illuminate\Database\Connection
    {
        return DB::connection('source');
    }

    protected function tgt(): \Illuminate\Database\Connection
    {
        return DB::connection('sqlite');
    }

    /** A value encrypted with the source server's key, as the source app stored it. */
    protected function sourceEncrypt(string $value, bool $serialize = false): string
    {
        $key = base64_decode(substr($this->sourceKey, 7));

        return (new Encrypter($key, (string) config('app.cipher')))->encrypt($value, $serialize);
    }

    protected function move(array $args = []): int
    {
        return $this->artisan('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args)->run();
    }

    /** The switch of the run order (spec 372 review 1): the freeze mark, a full catchup and a clean --verify --freeze-set (what company:activate waits for). */
    protected function freezeAndCatchUp(): void
    {
        foreach ([['--freeze-mark' => true], ['--phase' => 'catchup'], ['--verify' => true, '--freeze-set' => true]] as $args) {
            $code = \Illuminate\Support\Facades\Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true] + $args);
            $this->assertSame(0, $code, \Illuminate\Support\Facades\Artisan::output());
        }
    }

    protected function moveOutput(array $args): string
    {
        \Illuminate\Support\Facades\Artisan::call('company:move', ['--from' => 'likha'] + $args);

        return \Illuminate\Support\Facades\Artisan::output();
    }

    protected function user(\Illuminate\Database\Connection $db, int $id, string $email, array $extra = []): void
    {
        $db->table('users')->insert(['id' => $id, 'name' => 'U' . $id, 'email' => $email, 'password' => 'x'] + $extra);
    }
}
