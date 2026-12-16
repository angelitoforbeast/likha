<?php

namespace Tests\Feature\Company\S416;

require_once dirname(__DIR__) . '/368c/S3/SliceS3TestCase.php';

use App\Jobs\ImportMacroFromGoogleSheet;
use App\Models\AppSetting;
use App\Models\MacroGsheetSetting;
use App\Models\MacroImportRun;
use App\Models\MacroImportRunItem;
use App\Support\Company;
use App\Support\GoogleSheetsAuth;
use Google\Service\Sheets;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Company\ActiveCompanies;
use Tests\Feature\Company\Slice368cS3\SliceS3TestCase;

/**
 * Spec 416: each company's sheets use its own Google credential (storage/app/google/credentials-<company>.json), else
 * the server's storage/app/credentials.json. The server here is incepxion's (APP_COMPANY) with likha moved in, as on
 * production. Every credential file is a fake in a temp storage folder; nothing calls Google: a file that does not
 * exist or is not JSON fails in the client before any request.
 */
class GoogleCredentialsTest extends SliceS3TestCase
{
    private const SERVER_EMAIL = 'sheets@server-proj.iam.gserviceaccount.com';
    private const LIKHA_EMAIL = 'sheets@likha-proj.iam.gserviceaccount.com';
    private const KEY = 'not-a-real-key-416';

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'google-416-' . bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->storage . '/app/google');
        $this->app->useStoragePath($this->storage);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->storage));

        // Production: the server's own company is incepxion, likha's data moved in and is active.
        config(['company.default' => 'incepxion']);
        Company::flush();
        ActiveCompanies::activate('likha');
    }

    private function fakeCredential(string $path, string $email): void
    {
        File::put($path, json_encode([
            'type'         => 'service_account',
            'client_email' => $email,
            'client_id'    => '1',
            'private_key'  => self::KEY,
        ]));
    }

    private function serverFile(string $email = self::SERVER_EMAIL): void
    {
        $this->fakeCredential($this->storage . '/app/credentials.json', $email);
    }

    private function likhaFile(?string $raw = null): void
    {
        $path = $this->storage . '/app/google/credentials-likha.json';
        $raw === null ? $this->fakeCredential($path, self::LIKHA_EMAIL) : File::put($path, $raw);
    }

    private function emailOf(?string $company): ?string
    {
        return GoogleSheetsAuth::configure(new \Google\Client(), $company)->getConfig('client_email');
    }

    public function test_416_a_company_file_is_used_when_present_else_the_server_file(): void
    {
        $this->serverFile();
        $this->likhaFile();
        DB::table('app_settings')->insert(['key' => 'company.third.name', 'value' => 'Third']); // a company with no file of its own
        Company::flush();

        $this->assertSame(['company' => 'likha', 'source' => GoogleSheetsAuth::SOURCE_COMPANY, 'path' => $this->storage . DIRECTORY_SEPARATOR . 'app/google/credentials-likha.json'], GoogleSheetsAuth::source('likha'));
        $this->assertSame(self::LIKHA_EMAIL, $this->emailOf('likha'));

        foreach (['incepxion', 'third'] as $co) {
            $this->assertSame(GoogleSheetsAuth::SOURCE_SERVER, GoogleSheetsAuth::source($co)['source'], $co);
            $this->assertSame(self::SERVER_EMAIL, $this->emailOf($co), $co);
        }

        // No company named: the current one (a job's, a command's --company, the signed-in user's).
        $this->assertSame(self::SERVER_EMAIL, $this->emailOf(null));
        $this->assertSame(self::LIKHA_EMAIL, Company::as('likha', fn () => $this->emailOf(null)));

        // Not a slug: never a path outside the folder, the server's file.
        $this->assertNull(GoogleSheetsAuth::companyFile('../likha'));
        $this->assertSame(GoogleSheetsAuth::SOURCE_SERVER, GoogleSheetsAuth::source('../likha')['source']);
    }

    public function test_416_a_likha_sheet_setting_uses_the_likha_file_and_incepxion_the_server_file(): void
    {
        // The server's file is missing and likha's is not JSON: which one the import picked shows in the client's error,
        // thrown before any Google request.
        $this->likhaFile('{not json');
        $make = fn (string $co) => Company::as($co, function () {
            $setting = MacroGsheetSetting::create(['gsheet_name' => 'Orders', 'sheet_url' => 'https://docs.google.com/spreadsheets/d/s416/edit', 'sheet_range' => 'Orders!A2:P']);
            $run = MacroImportRun::create(['status' => 'queued', 'total_settings' => 1] + Company::hostColumns());
            MacroImportRunItem::create(['run_id' => $run->id, 'setting_id' => $setting->id, 'status' => 'queued']);

            return $run->id;
        });

        foreach (['likha' => 'invalid json for auth config', 'incepxion' => 'does not exist'] as $co => $error) {
            $runId = $make($co);
            try {
                Company::as($co, fn () => (new ImportMacroFromGoogleSheet($runId))->handle());
                $this->fail("{$co}: the import reached Google");
            } catch (\Throwable $e) {
                $this->assertStringContainsString($error, $e->getMessage(), $co);
            }
        }
    }

    public function test_416_the_night_import_with_company_likha_builds_its_client_with_the_likha_file(): void
    {
        // Only likha's file: a run that used the server's file fails in the client, one with likha's finishes.
        $this->likhaFile();
        config(['queue.failed.driver' => 'null']);
        // The import job goes through the real database queue and a real worker (the company rides in the payload).
        Bus::getFacadeRoot()->except(ImportMacroFromGoogleSheet::class);
        $queue = (fn () => $this->queue)->call(Queue::getFacadeRoot());
        Queue::swap($queue);
        $this->app->forgetInstance('queue.worker');
        Carbon::setTestNow('2026-12-17 01:00:00');
        foreach (['likha', 'incepxion'] as $co) Company::as($co, fn () => AppSetting::set('night_macro_import_enabled', '1'));

        $work = fn () => Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'orders', '--once' => true, '--stop-when-empty' => true]);
        $status = fn (?string $host) => DB::table('macro_import_runs')->where('host_scope', $host)->value('status');

        $this->assertSame(0, Artisan::call('night:import', ['kind' => 'macro', 'slot' => '1', '--company' => 'likha']));
        $work();
        $this->assertSame('done', $status('likha'));

        // The server's own company (no option) uses the server's file, missing here.
        $this->assertSame(0, Artisan::call('night:import', ['kind' => 'macro', 'slot' => '1']));
        $work();
        $this->assertSame('running', $status(null));

        Carbon::setTestNow();
    }

    public function test_416_screens_use_the_signed_in_users_company(): void
    {
        $this->likhaFile('{not json'); // the server's file is missing

        foreach (['likha' => 'invalid json for auth config', 'incepxion' => 'does not exist'] as $co => $error) {
            $this->actingAs($this->userOf($co))
                ->getJson('/conversation/cancel-detector/settings/fetch-sheets?sheet_url=' . urlencode('https://docs.google.com/spreadsheets/d/s416/edit'))
                ->assertStatus(500)
                ->assertJsonPath('ok', false)
                ->assertJson(fn ($json) => $json->where('detail', fn ($d) => str_contains((string) $d, $error))->etc());
        }
    }

    public function test_416_a_403_on_a_sheet_read_logs_company_setting_and_hint_without_secrets(): void
    {
        $this->serverFile();
        $this->likhaFile();
        Log::spy();

        $setting = Company::as('likha', fn () => MacroGsheetSetting::create(['gsheet_name' => 'Orders', 'sheet_url' => 'https://docs.google.com/spreadsheets/d/s416/edit', 'sheet_range' => 'Orders!A2:P']));
        $run = Company::as('likha', fn () => MacroImportRun::create(['status' => 'queued', 'total_settings' => 1] + Company::hostColumns()));
        MacroImportRunItem::create(['run_id' => $run->id, 'setting_id' => $setting->id, 'status' => 'queued']);
        $denied = new class {
            public function get($id, $range)
            {
                throw new \Google\Service\Exception('The caller does not have permission', 403);
            }
        };
        $job = new class($run->id) extends ImportMacroFromGoogleSheet {
            public $denied;

            protected function sheets(): Sheets
            {
                $sheets = new Sheets(GoogleSheetsAuth::configure(new \Google\Client()));
                $sheets->spreadsheets_values = $this->denied;

                return $sheets;
            }
        };
        $job->denied = $denied;
        Company::as('likha', fn () => $job->handle());

        Log::shouldHaveReceived('warning')->once()->with(GoogleSheetsAuth::DENIED_LOG, \Mockery::on(function ($ctx) use ($setting) {
            $this->assertSame([
                'company'    => 'likha',
                'setting_id' => $setting->id,
                'kind'       => 'macro',
                'source'     => GoogleSheetsAuth::SOURCE_COMPANY,
                'account'    => 'likha-proj.iam.gserviceaccount.com',
                'hint'       => "share the sheet with this company's Google account or connect Google",
            ], $ctx);

            return true;
        }));
        $this->assertSame('failed', MacroImportRunItem::where('run_id', $run->id)->value('status'));
    }

    public function test_416_google_credentials_prints_sources_and_domains_only(): void
    {
        $this->serverFile();
        $this->likhaFile();

        $this->assertSame(0, Artisan::call('google:credentials'));
        $out = Artisan::output();
        $this->assertMatchesRegularExpression('/incepxion\s*\|\s*server default\s*\|\s*server-proj\.iam\.gserviceaccount\.com/', $out);
        $this->assertMatchesRegularExpression('/likha\s*\|\s*company file\s*\|\s*likha-proj\.iam\.gserviceaccount\.com/', $out);
        foreach (['sheets@', self::KEY, 'private_key', 'client_id'] as $secret) $this->assertStringNotContainsString($secret, $out);

        // A company file that cannot be parsed: listed, and the command fails.
        $this->likhaFile('{not json');
        $this->assertSame(1, Artisan::call('google:credentials'));
        $out = Artisan::output();
        $this->assertMatchesRegularExpression('/likha\s*\|\s*company file \(cannot be parsed\)\s*\|\s*-/', $out);
        $this->assertStringContainsString('google/credentials-likha.json cannot be parsed', $out);
    }

    public function test_416_no_call_site_reads_the_credentials_file_but_the_resolver(): void
    {
        $bad = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') continue;
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(base_path()) + 1));
            if ($rel === 'app/Support/GoogleSheetsAuth.php') continue;
            if (str_contains((string) file_get_contents($f->getPathname()), 'credentials.json')) $bad[] = $rel;
        }
        $this->assertSame([], $bad);
    }
}
