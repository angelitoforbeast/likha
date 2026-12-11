<?php

namespace Tests\Feature\Company\Slice368bB;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\AppSetting;
use App\Models\PageSetting;
use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Spec 368b slice B (orders, order encode, Astra, macro output, encoder screens, night run, summaries): one sqlite
 * database built from every migration that runs on sqlite, with two companies in it. The server's default company is
 * likha; Shop L is a likha page, Shop I an incepxion page. Every outside call is faked.
 */
abstract class SliceBTestCase extends TestCase
{
    protected const L = 'Shop L';
    protected const I = 'Shop I';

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
        // Columns a MySQL-only migration adds or renames on the servers.
        \Illuminate\Support\Facades\Schema::table('macro_output', function (\Illuminate\Database\Schema\Blueprint $t) {
            foreach (['all_user_input'] as $c) if (!\Illuminate\Support\Facades\Schema::hasColumn('macro_output', $c)) $t->text($c)->nullable();
        });
        Http::preventStrayRequests();
        Http::fake();
        Bus::fake();
        Queue::fake();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        config(['company.default' => 'likha', 'company.rows' => true, 'app.debug' => true]);
        Company::flush();
    }

    /** Shop L is likha's, Shop I incepxion's (both written as page rows, as after the data move). */
    protected function twoCompanies(): void
    {
        $this->pageOf(self::L, 'likha');
        $this->pageOf(self::I, 'incepxion');
    }

    protected function pageOf(string $page, string $co): void
    {
        PageSetting::create(['page_name' => $page, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => $co, 'active' => true]);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        Company::flush();
    }

    protected function pageId(string $page, string $id): void
    {
        PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id, 'active' => true]);
        Company::flush();
    }

    /** A signed-in user of $co with $role (CEO by default). */
    protected function userOf(string $co, string $role = 'CEO'): User
    {
        $n = User::count() + 1;
        $user = User::create(['name' => "User {$n}", 'email' => "u{$n}@example.test", 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => $role]);
        if ($co !== Company::default()) AppSetting::set(Company::USER_PREFIX . $user->id, $co);
        \Tests\Feature\Company\ActiveCompanies::activate($co);
        Company::flush();

        return $user->fresh();
    }

    /** One macro_output row of $page; returns its id. */
    protected function order(string $page, array $over = []): int
    {
        $day = $over['ts_date'] ?? '2026-12-10';
        $dmy = \Carbon\Carbon::parse($day)->format('d-m-Y');

        return (int) DB::table('macro_output')->insertGetId($over + [
            'PAGE' => $page,
            'TIMESTAMP' => '10:15 ' . $dmy,
            'ts_date' => $day,
            'FULL NAME' => 'Ana ' . $page,
            'PHONE NUMBER' => '9171234567',
            'ADDRESS' => 'Blk 5 Lot 3',
            'PROVINCE' => 'CEBU',
            'CITY' => 'CEBU CITY',
            'BARANGAY' => 'LAHUG',
            'ITEM_NAME' => '1 x GLOW SERUM',
            'COD' => '998',
            'STATUS' => 'PROCEED',
            'fb_name' => 'Ana FB ' . $page,
        ]);
    }

    /** $call aborts with 404 (a direct controller call, outside the HTTP kernel). */
    protected function assertNotFoundFrom(callable $call): void
    {
        try {
            $call();
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('expected a 404');
    }

    protected function row(int $id): ?object
    {
        return DB::table('macro_output')->where('id', $id)->first();
    }
}
