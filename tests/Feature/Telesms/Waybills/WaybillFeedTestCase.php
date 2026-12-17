<?php

namespace Tests\Feature\Telesms\Waybills;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Models\User;
use App\Services\Telesms\WaybillFeed;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Spec 422: the base of the waybill feed tests. One sqlite database built from every migration that runs on sqlite (as
 * the spec 368b J&T tests do), plus the later/ index of spec 422. A fake TeleSMS (Http::fake, no real call) answers from
 * $answers in turn (the last one repeats; status 0 = timeout) and keeps every request in $seen.
 */
abstract class WaybillFeedTestCase extends TestCase
{
    protected const URL = 'https://telesms.example.test';
    protected const KEY = 'tsk_test_waybill_feed_key_0001';
    protected const POST_URL = 'https://telesms.example.test/api/v1/jnt-waybills';
    protected const INDEX_MIGRATION = 'database/migrations/later/2026_12_17_422000_add_host_updated_index_to_from_jnts.php';

    /** @var array<int, array{0: int, 1: array}> */
    protected array $answers = [];
    /** @var array<int, Request> */
    protected array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $migrator = app('migrator');
        if (!$migrator->repositoryExists()) $migrator->getRepository()->createRepository();
        foreach (glob(base_path('database/migrations/*.php')) as $file) {
            try {
                $migrator->run([$file]);
            } catch (\Throwable) {
                // MySQL-only statements (data fixes, MODIFY, information_schema): not needed here.
            }
        }
        $this->buildIndex();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Manila'));
        config(['company.default' => 'likha', 'services.telesms.url' => self::URL, 'services.telesms.order_feed_key' => self::KEY]);
        Company::flush();
        $this->answers = [[200, ['received' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'rejected' => []]]];
        Http::preventStrayRequests();
        Http::fake(['*' => fn (Request $r) => $this->answer($r)]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function buildIndex(): void
    {
        app('migrator')->run([base_path(self::INDEX_MIGRATION)]);
    }

    private function answer(Request $r)
    {
        $this->seen[] = $r;
        $a = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
        if ($a[0] === 0) throw new ConnectionException('timed out');
        if ($a[0] === 200 && !isset($a[1]['received'])) $a[1]['received'] = count($r->data()['rows'] ?? []);

        return Http::response($a[1], $a[0]);
    }

    /** @return array<int, Request> the POSTs to the waybill feed */
    protected function posts(): array
    {
        return array_values(array_filter($this->seen, fn (Request $r) => $r->method() === 'POST'));
    }

    /** @return array<int, string> the waybill numbers of every POST, in order */
    protected function sentWaybills(): array
    {
        $out = [];
        foreach ($this->posts() as $p) foreach ($p->data()['rows'] as $row) $out[] = $row['waybill_number'];

        return $out;
    }

    /** A from_jnts row; $updated = its updated_at (Manila). $co: the company of the row (null = the server's own). */
    protected function jnt(string $waybill, string $updated, array $attrs = [], ?string $co = null): int
    {
        return (int) DB::table('from_jnts')->insertGetId(array_merge([
            'waybill_number' => $waybill, 'submission_time' => '2026-12-01 09:30:00', 'receiver' => 'Ana Cruz', 'receiver_cellphone' => '09171234567',
            'sender' => 'Sender L', 'sender_phone' => '09180000000', 'item_name' => 'Slim Tea', 'item_weight' => 0.5, 'cod' => '998.00',
            'valuation_fee' => 0, 'total_shipping_cost' => 85, 'payment_method' => 'COD', 'remarks' => null, 'province' => 'Cavite',
            'city' => 'Imus', 'barangay' => 'Anabu', 'address' => 'Blk 1 Lot 2', 'status' => 'In Transit', 'signingtime' => null,
            'rts_reason' => null, 'rider_name' => 'Rider R', 'rider_phone' => '09190000000',
            'created_at' => $updated, 'updated_at' => $updated,
        ], $co === null ? [] : ['host_scope' => $co], $attrs));
    }

    /** Turns the feed on for the current company the way the page does. */
    protected function turnOn(?string $co = null): void
    {
        $co === null ? app(WaybillFeed::class)->setEnabled(true) : Company::as($co, fn () => app(WaybillFeed::class)->setEnabled(true));
    }

    /** The feed's stored state of the current company (or $co). */
    protected function state(?string $co = null): array
    {
        return $co === null ? WaybillFeed::state() : Company::as($co, fn () => WaybillFeed::state());
    }

    /** Runs the command (as $co when given); returns its exit code. */
    protected function sendRun(?string $co = null): int
    {
        return $this->withoutMockingConsoleOutput()->artisan('telesms:send-waybills', $co === null ? [] : ['--company' => $co]);
    }

    /** Two companies on this database: likha (the server's own) and incepxion, active, with a page each. */
    protected function twoCompanies(): void
    {
        config(['company.rows' => true]);
        foreach (['likha' => 'Shop L', 'incepxion' => 'Shop I'] as $co => $page) {
            \Tests\Feature\Company\ActiveCompanies::activate($co);
            PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
        }
        Company::flush();
    }

    /** A company's own TeleSMS URL and key rows (as company:import-config writes them). */
    protected function telesmsOf(string $co, string $url, string $key): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'company.' . $co . '.config.services.telesms.url'], ['value' => $url]);
        DB::table('app_settings')->updateOrInsert(['key' => 'company.' . $co . '.config.services.telesms.order_feed_key'], ['value' => Crypt::encryptString($key)]);
        Company::flush();
    }

    /** Signs in a user of $co with $role. */
    protected function signIn(string $co = 'likha', string $role = 'CEO'): User
    {
        static $n = 0;
        $n++;
        $user = User::create(['name' => "User {$co} {$n}", 'email' => "w{$n}.{$co}@example.test", 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => $role]);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        AppSetting::set(Company::USER_PREFIX . $user->id, $co);
        Company::flush();
        $this->actingAs($user->fresh());

        return $user;
    }
}
