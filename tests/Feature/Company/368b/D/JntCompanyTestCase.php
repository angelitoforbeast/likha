<?php

namespace Tests\Feature\Company\Slice368bD;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Spec 368b, slice D (J&T): one sqlite database built from every migration that runs on sqlite, with two companies.
 * The server's default is likha; Shop L is a likha page, Shop I and Shop I2 are incepxion pages. J&T rows get their
 * company through the sender (from_jnts.sender → page_sender_mappings → page): Sender L → Shop L, Sender I → Shop I.
 */
abstract class JntCompanyTestCase extends TestCase
{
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
        config(['company.default' => 'likha', 'company.rows' => true]);
        Http::preventStrayRequests();
        Http::fake();
        Queue::fake();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        config(['app.debug' => true]);
        Company::flush();
    }

    /** The MySQL functions some J&T screens use (STR_TO_DATE with '%H:%i %d-%m-%Y' or '%d-%m-%Y', RIGHT), for sqlite. */
    protected function mysqlFunctions(): void
    {
        $pdo = DB::connection()->getPdo();
        $add = fn (string $name, callable $fn, int $args) => method_exists($pdo, 'createFunction')
            ? $pdo->createFunction($name, $fn, $args) : $pdo->sqliteCreateFunction($name, $fn, $args);
        $add('STR_TO_DATE', function ($value, $format) {
            $php = strtr((string) $format, ['%H' => 'H', '%i' => 'i', '%d' => 'd', '%m' => 'm', '%Y' => 'Y']);
            $d = \DateTime::createFromFormat('!' . $php, trim((string) $value));

            return $d ? $d->format(str_contains($php, 'H') ? 'Y-m-d H:i:s' : 'Y-m-d') : null;
        }, 2);
        $add('RIGHT', fn ($s, $n) => mb_substr((string) $s, -((int) $n)), 2);
    }

    protected function pageOf(string $page, string $co): void
    {
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
        Company::flush();
    }

    protected function senderOf(string $page, string $sender, ?string $item = null): void
    {
        // Spec 368d amendment C1: a mapping is its company's row (host_scope, NULL = the server's own), as the sender-name
        // screen saves it when that company's user adds it.
        $co = Company::ofPage($page);
        $host = $co === null ? [] : Company::hostColumns($co);
        DB::table('page_sender_mappings')->insert(['PAGE' => $page, 'SENDER_NAME' => $sender, 'item_name' => $item,
            'created_at' => now(), 'updated_at' => now()] + $host);
        Company::flush();
    }

    /** Two companies in one database; each page with its sender. */
    protected function twoCompanies(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->pageOf('Shop I', 'incepxion');
        $this->pageOf('Shop I2', 'incepxion');
        $this->senderOf('Shop L', 'Sender L');
        $this->senderOf('Shop I', 'Sender I');
    }

    /** Signs in a user of $co with $role (CEO: every screen opens). */
    protected function signIn(string $co, string $role = 'CEO'): User
    {
        static $n = 0;
        $n++;
        $user = User::create(['name' => "User {$co} {$n}", 'email' => "u{$n}.{$co}@example.test", 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => $role]);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        AppSetting::set(Company::USER_PREFIX . $user->id, $co);
        Company::flush();
        $this->actingAs($user->fresh());

        return $user;
    }

    protected function macro(string $page, array $attrs = []): int
    {
        return (int) DB::table('macro_output')->insertGetId(array_merge([
            'PAGE' => $page, 'ITEM_NAME' => 'Item ' . $page, 'STATUS' => 'PROCEED', 'ts_date' => '2026-12-01 10:00:00',
            'TIMESTAMP' => '10:00 01-12-2026', 'FULL NAME' => 'Buyer', 'PHONE NUMBER' => '09170000000', 'ADDRESS' => 'Addr',
            'PROVINCE' => 'Prov', 'CITY' => 'City', 'BARANGAY' => 'Brgy', 'COD' => '100', 'validate_1' => 1, 'validate_2' => 1,
            'item_checker' => 1,
        ], $attrs));
    }

    protected function jnt(string $sender, array $attrs = []): int
    {
        static $wb = 0;
        $wb++;

        return (int) DB::table('from_jnts')->insertGetId(array_merge([
            'waybill_number' => 'WB' . $wb, 'sender' => $sender, 'item_name' => 'Item ' . $sender, 'status' => 'In Transit',
            'cod' => '100', 'submission_time' => '2026-12-01 10:00:00', 'receiver' => 'Buyer ' . $sender,
            'created_at' => now(), 'updated_at' => now(),
        ], $this->hostOf($sender), $attrs));
    }

    /**
     * Spec 368c amendment 1: a J&T row carries its company (host_scope), stamped when it was written. The fixture rows get
     * the company of their sender's page (NULL for the server's default company, as an upload of that company writes).
     */
    protected function hostOf(string $sender): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('from_jnts', 'host_scope')) return [];
        $key = mb_strtolower(trim($sender));
        $page = DB::table('page_sender_mappings')->get(['PAGE', 'SENDER_NAME'])
            ->first(fn ($m) => mb_strtolower(trim((string) $m->SENDER_NAME)) === $key)?->PAGE;
        $co = $page === null ? null : Company::ofPage((string) $page);

        return ['host_scope' => $co === null || Company::isDefault($co) ? null : $co];
    }
}
