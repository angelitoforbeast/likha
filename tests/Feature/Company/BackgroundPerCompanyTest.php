<?php

namespace Tests\Feature\Company;

use App\Console\Concerns\RunsForCompany;
use App\Models\AppSetting;
use App\Services\RtsProjection;
use App\Support\Company;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

/** S-368.G: the background work whose result belongs to one company runs once per company, as that company. */
class BackgroundPerCompanyTest extends CompanyTestCase
{
    private function commands(): array
    {
        return array_map(fn ($e) => (string) $e->command, $this->events());
    }

    /** The schedule routes/console.php defines now (with this test's rows). */
    private function events(): array
    {
        \Illuminate\Support\Facades\Schedule::swap($schedule = new Schedule());
        require base_path('routes/console.php');

        return $schedule->events();
    }

    public function test_S_368_I_one_company_adds_no_schedule_entry(): void
    {
        $list = $this->commands();
        $this->assertNotEmpty($list);
        $this->assertSame([], array_values(array_filter($list, fn ($c) => str_contains($c, '--company'))));
    }

    public function test_S_368_G_a_second_company_gets_its_own_entries_at_its_own_times(): void
    {
        $this->twoCompanies();
        AppSetting::set('hold_snapshot_time', '06:00');
        Company::as('incepxion', fn () => AppSetting::set('hold_snapshot_time', '07:15'));

        $events = $this->events();
        $mine = array_values(array_filter($events, fn ($e) => str_contains((string) $e->command, '--company=incepxion')));
        $names = array_map(fn ($e) => preg_replace('/^.*artisan["\']? /', '', (string) $e->command), $mine);

        foreach (['holds:snapshot --company=incepxion', 'rts:learn --company=incepxion', 'nexus:sync-stock --company=incepxion', 'stock:warm --company=incepxion'] as $want) {
            $this->assertContains($want, $names);
        }
        $snap = array_values(array_filter($mine, fn ($e) => str_contains((string) $e->command, 'holds:snapshot')))[0];
        $this->assertSame('15 7 * * *', $snap->expression, 'the company\'s own snapshot time');
        $this->assertNotContains('chatbot:results-warm --company=incepxion', $names);
    }

    public function test_S_368_G_the_company_option_runs_the_command_as_that_company(): void
    {
        $this->twoCompanies();
        $cmd = new class extends Command {
            use RunsForCompany;

            protected $signature = 'test:company-seen';

            public function handle(): int
            {
                AppSetting::set(RtsProjection::KEY, '{"by":"' . Company::current() . '"}');

                return self::SUCCESS;
            }
        };
        $this->app->make(Kernel::class)->registerCommand($cmd);

        $this->assertSame(0, Artisan::call('test:company-seen'));
        $this->assertSame(0, Artisan::call('test:company-seen', ['--company' => 'incepxion']));
        $this->assertSame('{"by":"likha"}', AppSetting::get(RtsProjection::KEY));
        $this->assertSame('{"by":"incepxion"}', Company::as('incepxion', fn () => AppSetting::get(RtsProjection::KEY)), 'each company has its own rates');
        $this->assertSame(1, Artisan::call('test:company-seen', ['--company' => 'nope']));
    }
}
