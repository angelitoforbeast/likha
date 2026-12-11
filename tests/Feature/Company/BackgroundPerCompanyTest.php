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
    /** @return array<string, string> "command line without artisan" => cron expression, of the entries with --company=$co */
    private function entriesOf(string $co): array
    {
        $out = [];
        foreach ($this->events() as $e) {
            if (!str_contains((string) $e->command, '--company=' . $co)) continue;
            $name = preg_replace('/^.*artisan["\']? /', '', (string) $e->command);
            $this->assertArrayNotHasKey($name, $out, 'one entry per command and company: ' . $name);
            $out[$name] = $e->expression;
        }

        return $out;
    }

    public function test_D7_an_inactive_company_gets_no_schedule_entry(): void
    {
        $this->twoCompanies();
        ActiveCompanies::onlyDefault(); // its pages are on the server, but it is not active
        $this->assertSame([], array_values(array_filter($this->commands(), fn ($c) => str_contains($c, '--company'))));
    }

    public function test_D7_13_each_per_company_command_runs_once_per_other_active_company_on_its_base_schedule(): void
    {
        $this->twoCompanies();
        $this->companyRow('acme', 'name', 'Acme');
        ActiveCompanies::activate('acme');

        $base = [];
        foreach ($this->events() as $e) {
            if (!str_contains((string) $e->command, '--company')) $base[preg_replace('/^.*artisan["\']? /', '', (string) $e->command)] = $e->expression;
        }
        foreach (['incepxion', 'acme'] as $co) {
            $mine = $this->entriesOf($co);
            foreach (['order-encode:compare', 'order-encode:compare-final', 'order-encode:forbeast-resume', 'order-encode:notes-build --days=3', 'jnt:track-sync-auto'] as $cmd) {
                $this->assertArrayHasKey($cmd . ' --company=' . $co, $mine, $co . ': ' . $cmd);
                $this->assertSame($base[$cmd], $mine[$cmd . ' --company=' . $co], $co . ': ' . $cmd . ' runs on its base schedule');
            }
        }
        $this->assertSame([], $this->entriesOf('likha'), 'the server\'s own company keeps its plain entries');
    }

    /** Commands listed in the loop that do not take --company yet: added by the slice that owns them (spec 368c). */
    private const WAITING_FOR_COMPANY_OPTION = [
        'order-encode:notes-build' => 'slice 3 (address notes per company, D4/#17)',
    ];

    public function test_D7_every_per_company_command_takes_the_company_option(): void
    {
        $this->twoCompanies();
        $all = \Illuminate\Support\Facades\Artisan::all();
        $missing = [];
        foreach (array_keys($this->entriesOf('incepxion')) as $line) {
            $name = strtok($line, ' ');
            $this->assertArrayHasKey($name, $all, $name);
            if (!$all[$name]->getDefinition()->hasOption('company')) $missing[] = $name;
        }
        $this->assertSame(array_keys(self::WAITING_FOR_COMPANY_OPTION), array_values(array_unique($missing)),
            'a per-company command must accept --company (RunsForCompany); remove it from WAITING_FOR_COMPANY_OPTION once it does');
    }
}
