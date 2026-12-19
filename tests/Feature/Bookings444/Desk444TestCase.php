<?php

namespace Tests\Feature\Bookings444;

use App\Models\Appointment;
use App\Models\User;
use App\Services\Bookings\BookingDesk;
use App\Services\Bookings\Bookings;
use App\Services\Bookings\BookingSettings;
use App\Services\Bookings\BookingSetup;
use App\Services\Bookings\OpenTimes;
use App\Support\Company;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Bookings412\BookingTestCase;

require_once __DIR__ . '/../Bookings412/BookingTestCase.php';

/**
 * Spec 444 tests: the spec 412 booking base (now Tuesday 2026-12-15 10:00 Manila; Luna Dental, a Likha page, with
 * Cleaning 45 min, Filling 30 min, Dr. Sofia Reyes and Dr. Carlo Lim, Mon-Fri 9:00-12:00 and 13:00-17:00) plus the
 * desk's helpers: the CEO of Likha, the desk's JSON routes and the open times as "H:i" lists.
 */
abstract class Desk444TestCase extends BookingTestCase
{
    protected const DAY = '2026-12-16'; // Wednesday

    protected User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPage();
        $this->ceo = $this->person('likha', 'CEO');
        $this->allowIp('likha', '203.0.113.9');
        $this->allowIp('incepxion', '203.0.113.9');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    }

    protected function settings(array $in): void
    {
        $errors = Company::as('likha', fn () => app(BookingSettings::class)->save(self::PAGE, $in, null));
        $this->assertSame([], $errors);
    }

    protected function buffer(int $serviceId, int $minutes): void
    {
        \App\Models\BookingService::whereKey($serviceId)->update(['buffer_min' => $minutes]);
    }

    /** The open times ("H:i") of a day: Messenger rules ($desk false) or the desk's (15-min starts, no minimum notice). */
    protected function open(string $date = self::DAY, ?int $staffId = null, string $service = 'Cleaning', bool $desk = false, ?int $duration = null): array
    {
        return Company::as('likha', function () use ($date, $staffId, $service, $desk, $duration) {
            $b = app(Bookings::class);
            $svc = $b->service('likha', self::PAGE, $service);
            $staff = $staffId ? $b->staff('likha', self::PAGE, (string) $staffId) : null;
            $opt = $desk ? OpenTimes::desk($duration) : [];

            return array_map(fn ($o) => $o['at']->format('H:i'), app(OpenTimes::class)->times('likha', self::PAGE, $date, $svc, $staff, null, null, $opt));
        });
    }

    protected function create(array $in, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->ceo)->postJson('/bookings/appointments', $in + ['page' => self::PAGE, 'source' => 'walk_in', 'service' => $this->cleaning->id,
            'date' => self::DAY, 'customer_name' => 'Walk-in Paolo']);
    }

    protected function change(int $id, array $in, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->ceo)->patchJson('/bookings/appointments/' . $id, $in);
    }

    protected function block(array $in, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->ceo)->postJson('/bookings/blocks', $in + ['page' => self::PAGE, 'date' => self::DAY]);
    }

    /** The card of a booking as the day panel shows it. */
    protected function card(int $id, string $date = self::DAY): array
    {
        $day = $this->actingAs($this->ceo)->getJson('/bookings/data/day?page=Luna%20Dental&date=' . $date)->assertOk()->json();
        foreach ($day['cards'] as $c) if ($c['id'] === $id) return $c;
        $this->fail('no card ' . $id);
    }

    protected function version(int $id): int
    {
        return Company::as('likha', fn () => app(Bookings::class)->version($id));
    }

    protected function desk(): BookingDesk
    {
        return app(BookingDesk::class);
    }

    protected function a(int $id): Appointment
    {
        return Appointment::findOrFail($id);
    }
}
