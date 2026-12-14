<?php

namespace Tests\Feature\Company\S381;

use App\Services\RtsProjection;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L20 (S-381.4): the daily Mira RTS estimate runs for each active company, as that company (its own orders,
 * J&T rows and analyst rows), at the base entry's time.
 */
class L20RtsDailyEstimatePerCompanyTest extends JntCompanyTestCase
{
    /** @return array<int, \Illuminate\Console\Scheduling\Event> */
    private function events(): array
    {
        \Illuminate\Support\Facades\Schedule::swap($schedule = new Schedule());
        require base_path('routes/console.php');

        return $schedule->events();
    }

    public function test_S_381_4_L20_the_daily_estimate_is_scheduled_for_each_active_company(): void
    {
        $this->twoCompanies();
        $daily = array_values(array_filter($this->events(), fn ($e) => str_contains((string) $e->command, 'rts:daily-estimate')));
        $names = array_map(fn ($e) => preg_replace('/^.*artisan["\']? /', '', (string) $e->command), $daily);

        $this->assertSame(['rts:daily-estimate', 'rts:daily-estimate --company=incepxion'], $names);
        $this->assertSame($daily[0]->expression, $daily[1]->expression, 'the base entry\'s time');
        $this->assertSame($daily[0]->timezone, $daily[1]->timezone);
    }

    public function test_S_381_4_L20_the_company_option_runs_the_estimate_as_that_company(): void
    {
        $this->twoCompanies();
        Carbon::setTestNow(Carbon::parse('2026-12-15 06:00:00', 'Asia/Manila'));
        $seen = new \ArrayObject();
        $this->app->bind(RtsProjection::class, fn () => new class($seen) extends RtsProjection {
            public function __construct(private \ArrayObject $seen) {}
            public function rows(string $from, string $to, ?Carbon $asOf = null, string|array|null $price = null): array
            {
                $this->seen[] = Company::current();

                return [];
            }
        });

        $this->assertSame(0, Artisan::call('rts:daily-estimate', ['--company' => 'incepxion']));
        $this->assertSame(0, Artisan::call('rts:daily-estimate'));
        $this->assertSame(['incepxion', 'likha'], array_values(array_unique($seen->getArrayCopy())));
        Carbon::setTestNow();
    }
}
