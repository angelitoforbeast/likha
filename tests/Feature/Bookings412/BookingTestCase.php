<?php

namespace Tests\Feature\Bookings412;

use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Services\Bookings\BookingMessenger;
use App\Services\Bookings\Bookings;
use App\Services\Bookings\BookingSettings;
use App\Services\Bookings\BookingSetup;
use App\Support\BusinessType;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Org389\Org389TestCase;

require_once __DIR__ . '/../Org389/Org389TestCase.php';

/**
 * Spec 412 tests: the identity API base of spec 379/389 (two active companies: Incepxion the server's, Likha the second;
 * page settings; the org chart) plus the booking tables, the chatbot flow tables and a fake Messenger (no network: every
 * send is recorded here). Now is Tuesday 2026-12-15 10:00 Manila. "Luna Dental" is a Likha page (Facebook id 5001) with
 * Cleaning (45 min), Filling (30 min, asks "Preferred branch"), Dr. Sofia Reyes and Dr. Carlo Lim, both Mon-Fri 9:00-12:00
 * and 13:00-17:00.
 */
abstract class BookingTestCase extends Org389TestCase
{
    protected const PAGE = 'Luna Dental';

    /** @var list<array{page: string, page_id: string, psid: string, text: string}> */
    public array $sent = [];
    /** The fake Messenger's answer: sent, or failed with this error. */
    public ?string $failWith = null;
    /** Spec 447: the quick replies and the messaging type of each send (same index as $sent). */
    public array $quick = [];
    public array $types = [];
    protected BookingService $cleaning;
    protected BookingService $filling;
    protected BookingStaff $reyes;
    protected BookingStaff $lim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-15 10:00:00', 'Asia/Manila'));
        Http::preventStrayRequests();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_11_14_100000_add_template_code_to_chatbot_flows.php',
            'database/migrations/2026_12_17_412000_create_booking_tables.php',
            'database/migrations/2026_12_17_418000_add_reminded_starts_to_appointments.php',
            // Spec 444: blocks (service_id nullable), pending hold, service buffer and the booking history.
            'database/migrations/2026_12_20_444000_add_block_and_hold_to_appointments.php',
            'database/migrations/2026_12_20_444100_add_buffer_to_booking_services.php',
            'database/migrations/2026_12_20_444200_create_appointment_history_table.php',
        ]]);
        Cache::flush();
        $test = $this;
        $this->app->instance(BookingMessenger::class, new class($test) extends BookingMessenger {
            public function __construct(private $test)
            {
            }

            public function send(string $pageName, string $pageId, string $psid, string $text): array
            {
                $this->test->sent[] = ['page' => $pageName, 'page_id' => $pageId, 'psid' => $psid, 'text' => $text];

                return $this->test->failWith === null ? ['status' => 'sent', 'error' => null] : ['status' => 'failed', 'error' => $this->test->failWith];
            }

            // Spec 447: a message with quick replies and its messaging type; the quick replies and the type are kept apart
            // (quick[i], types[i] belong to sent[i]).
            public function message(string $pageName, string $pageId, string $psid, string $text, array $quick = [], string $type = \App\Services\Chatbot\MessagingProvider::UPDATE): array
            {
                $this->test->quick[count($this->test->sent)] = $quick;
                $this->test->types[count($this->test->sent)] = $type;

                return $this->send($pageName, $pageId, $psid, $text);
            }
        });
        config(['services.chatbot.replies_enabled' => true]);
    }

    protected function appointmentsCompany(string $co = 'likha'): void
    {
        $this->assertNull(BusinessType::set($co, 'appointments'));
    }

    /** The Luna Dental page with its services, staff and hours (Likha, Appointments). */
    protected function seedPage(string $page = self::PAGE, string $pageId = '5001', string $co = 'likha'): void
    {
        $this->appointmentsCompany($co);
        $this->fbPage($page, $pageId, $co);
        Company::as($co, function () use ($page, $co) {
            $setup = app(BookingSetup::class);
            $setup->saveServices($co, $page, [
                ['name' => 'Cleaning', 'duration_min' => 45, 'price' => 1500, 'color' => 'green'],
                ['name' => 'Filling', 'duration_min' => 30, 'color' => 'blue', 'fields' => [['label' => 'Preferred branch', 'required' => true], ['label' => 'Payment method']]],
            ], null);
            [$this->cleaning, $this->filling] = $setup->services($co, $page);
            $setup->saveStaff($co, $page, [['name' => 'Sofia Reyes', 'title' => 'Dr.'], ['name' => 'Carlo Lim', 'title' => 'Dr.']], null);
            [$this->reyes, $this->lim] = $setup->staff($co, $page);
            $week = [];
            foreach ([1, 2, 3, 4, 5] as $d) $week[$d] = [['start' => '09:00', 'end' => '12:00'], ['start' => '13:00', 'end' => '17:00']];
            foreach ([$this->reyes, $this->lim] as $s) $setup->saveHours($co, $s, ['weekly' => $week], false);
        });
    }

    protected function book(array $in, string $source = 'messenger', string $co = 'likha', string $page = self::PAGE): Appointment
    {
        return Company::as($co, fn () => app(Bookings::class)->book($co, $page, $in + ['customer_name' => 'Isabel Mendoza', 'psid' => '7001', 'service' => 'Cleaning'], $source));
    }

    /** Amendment 412-3 (a): the CEO removes the Bookings permission of $role (the permission map, /owner/nav-settings). */
    protected function navDenies(string $role): void
    {
        $id = \Illuminate\Support\Facades\DB::table('nav_links')->where('key', 'bookings')->value('id');
        $this->assertNotNull($id, 'the Bookings nav link is there');
        \Illuminate\Support\Facades\DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $id, 'role' => $role], ['is_visible' => false]);
    }

    /** Open the /bookings link of the nav for $role (the permission map). */
    protected function navAllows(string $role): void
    {
        $id = \Illuminate\Support\Facades\DB::table('nav_links')->where('key', 'bookings')->value('id');
        $this->assertNotNull($id, 'the Bookings nav link is there');
        \Illuminate\Support\Facades\DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $id, 'role' => $role], ['is_visible' => true]);
    }
}
