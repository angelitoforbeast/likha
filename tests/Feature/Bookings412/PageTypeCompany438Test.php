<?php

namespace Tests\Feature\Bookings412;

use App\Console\Concerns\RunsForCompany;
use App\Services\Bookings\BookingPages;
use App\Services\Chatbot\PageGenerate;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\PageType;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/BookingTestCase.php';

/** A command that asks a page's type, as every scheduled per-company command runs (--company, RunsForCompany). */
class PageTypeProbe438 extends Command
{
    use RunsForCompany;

    protected $signature = 'test:page-type-438 {page}';

    public function handle(): int
    {
        $this->line(Company::current() . ' ' . PageType::of((string) $this->argument('page')));

        return self::SUCCESS;
    }
}

/** A queued job that asks a page's type (it runs as the company that dispatched it). */
class PageTypeJob438 implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Foundation\Bus\Dispatchable, \Illuminate\Queue\InteractsWithQueue, \Illuminate\Bus\Queueable;

    public function __construct(public string $page)
    {
    }

    public function handle(): void
    {
        Cache::put('t438-job', [Company::current(), PageType::of($this->page)]);
    }
}

/**
 * Spec 438: a page's type is read in the page's own company, whatever company the work runs as. Production's shape
 * (BookingTestCase): Incepxion the server's company (Orders), Likha the second. "Tech Flask Ph" is a Likha page set to
 * Appointments while Likha is an Orders company; "Glow Spa" an Incepxion page set to Appointments; "Kape Shop" an
 * Incepxion page with no type row; "Luna Dental" a Likha page with no type row.
 */
class PageTypeCompany438Test extends BookingTestCase
{
    private const FLASK = 'Tech Flask Ph';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage(); // Luna Dental, Likha (Appointments: seedPage makes Likha an Appointments company)
        $this->fbPage(self::FLASK, '5009', 'likha');
        $this->fbPage('Kape Shop', '6001', 'incepxion');
        $this->fbPage('Glow Spa', '6002', 'incepxion');
        Company::as('likha', fn () => $this->assertNull(PageType::set(self::FLASK, 'appointments', null)));
        Company::as('incepxion', fn () => $this->assertNull(PageType::set('Glow Spa', 'appointments', null)));
        $this->assertNull(BusinessType::set('likha', 'orders')); // as on production: Likha is an Orders company
        $this->app[ConsoleKernel::class]->registerCommand($this->app->make(PageTypeProbe438::class));
    }

    public function test_438_3_a_likha_appointments_page_under_the_incepxion_context_answers_appointments(): void
    {
        // The command line, a webhook before it switches company: no user, no context = the server's company.
        $this->assertSame('incepxion', Company::current());
        $this->assertSame('appointments', PageType::of(self::FLASK), 'no context (CLI, webhook): the page\'s own row');
        $this->assertTrue(PageType::appointments(self::FLASK));
        $this->assertSame([self::FLASK => 'appointments'], PageType::ofPages([self::FLASK]));
        // Any work running as Incepxion (a job it dispatched, a webhook switched to it), also with the company named.
        $this->assertSame('appointments', Company::as('incepxion', fn () => PageType::of(self::FLASK)));
        $this->assertSame('appointments', PageType::of(self::FLASK, 'incepxion'), 'a caller naming the wrong company');
        // The site (Likha) still reads it, as before.
        $this->assertSame('appointments', Company::as('likha', fn () => PageType::of(self::FLASK)));
    }

    public function test_438_3_a_queue_job_dispatched_by_incepxion_reads_the_likha_page_type(): void
    {
        Company::as('incepxion', fn () => dispatch(new PageTypeJob438(self::FLASK)));
        $this->assertSame(['incepxion', 'appointments'], Cache::get('t438-job'), 'the job runs as Incepxion and reads the page\'s own type');
    }

    public function test_438_3_a_scheduled_command_with_or_without_company_reads_the_page_type(): void
    {
        $this->assertSame(0, Artisan::call('test:page-type-438', ['page' => self::FLASK]));
        $this->assertSame('incepxion appointments', trim(Artisan::output()), 'the server\'s company (no --company)');
        $this->assertSame(0, Artisan::call('test:page-type-438', ['page' => self::FLASK, '--company' => 'incepxion']));
        $this->assertSame('incepxion appointments', trim(Artisan::output()));
        $this->assertSame(0, Artisan::call('test:page-type-438', ['page' => 'Glow Spa', '--company' => 'likha']));
        $this->assertSame('likha appointments', trim(Artisan::output()), 'an Incepxion page from a Likha run');
    }

    public function test_438_3_generate_plans_the_appointments_fields_under_the_incepxion_context(): void
    {
        $this->assertSame('appointments', Company::as('incepxion', fn () => app(PageGenerate::class)->plan(self::FLASK, null)['type']));
    }

    public function test_438_3_an_incepxion_page_under_the_likha_context_answers_its_own_type(): void
    {
        $this->assertSame('appointments', Company::as('likha', fn () => PageType::of('Glow Spa')));
        $this->assertSame('orders', Company::as('likha', fn () => PageType::of('Kape Shop')));
        $this->assertSame(['Glow Spa' => 'appointments', 'Kape Shop' => 'orders', self::FLASK => 'appointments'],
            Company::as('likha', fn () => PageType::ofPages(['Glow Spa', 'Kape Shop', self::FLASK])), 'one call, pages of both companies, in the order asked');
        $this->assertSame(['Kape Shop' => 'orders', 'Glow Spa' => 'appointments'], PageType::ofPages(['Kape Shop', 'Glow Spa'], 'likha'));
    }

    public function test_438_3_a_page_with_no_row_falls_back_to_its_own_company_business_type(): void
    {
        // Each company's type differs from the other's, so a fallback to the asking company shows.
        $this->assertNull(BusinessType::set('likha', 'appointments'));
        $this->assertSame('orders', BusinessType::of('incepxion'));
        $this->assertSame('appointments', PageType::of(self::PAGE), 'Luna Dental (Likha, no row) from the server\'s company');
        $this->assertSame('appointments', PageType::of(self::PAGE, 'incepxion'));
        $this->assertSame('orders', Company::as('likha', fn () => PageType::of('Kape Shop')), 'Kape Shop (Incepxion, no row) from Likha');
        $this->assertSame('orders', PageType::of('Kape Shop', 'likha'));
        $this->assertNull(BusinessType::set('likha', 'orders'));
        $this->assertNull(BusinessType::set('incepxion', 'appointments'));
        $this->assertSame('orders', Company::as('incepxion', fn () => PageType::of(self::PAGE)), 'Likha is Orders again: its page is too');
        $this->assertSame('appointments', Company::as('likha', fn () => PageType::of('Kape Shop')), 'Incepxion is Appointments: its page is too');
    }

    public function test_438_3_company_isolation_is_unchanged(): void
    {
        $before = DB::table('page_settings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        foreach (['incepxion', 'likha'] as $co) {
            Company::as($co, fn () => PageType::ofPages([self::FLASK, self::PAGE, 'Kape Shop', 'Glow Spa']));
        }
        $this->assertSame($before, DB::table('page_settings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'reading types writes nothing');
        // Incepxion is an Orders company whose one Appointments page is Glow Spa: Likha's Appointments page is not its own.
        $this->assertSame(['glow spa' => 'Glow Spa'], Company::as('incepxion', fn () => BookingPages::appointmentsOf('incepxion')));
        $this->assertNull(BookingPages::ofCompanyPage('incepxion', self::FLASK));
        $this->assertSame([], array_intersect(['Glow Spa', 'Kape Shop'], Company::as('likha', fn () => BookingPages::appointmentsOf('likha'))));
        $this->assertSame(self::FLASK, BookingPages::ofCompanyPage('likha', self::FLASK));
        // A company's own "takes appointments" stays its own rows.
        $this->assertNull(PageType::set('Glow Spa', 'orders', null));
        $this->assertFalse(PageType::companyHasAppointments('incepxion'), 'Likha\'s Appointments page does not make Incepxion take bookings');
        $this->assertTrue(PageType::companyHasAppointments('likha'));
    }
}
