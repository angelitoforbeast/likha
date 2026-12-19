<?php

namespace Tests\Feature\Bookings444;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Bookings412\BookingTestCase;

require_once __DIR__ . '/../Bookings412/BookingTestCase.php';

/** Spec 444 "Done when": the migrations run on a fresh database and on one with appointments (those rows unchanged). */
class MigrationsTest extends BookingTestCase
{
    private const MIGRATIONS = [
        'database/migrations/2026_12_20_444000_add_block_and_hold_to_appointments.php',
        'database/migrations/2026_12_20_444100_add_buffer_to_booking_services.php',
        'database/migrations/2026_12_20_444200_create_appointment_history_table.php',
    ];

    private function row(array $over = []): array
    {
        return $over + ['host_scope' => 'likha', 'page_key' => 'luna dental', 'page_name' => 'Luna Dental', 'service_id' => 1, 'staff_id' => 1, 'customer_name' => 'Ana',
            'starts_at' => '2026-12-16 09:00:00', 'ends_at' => '2026-12-16 09:45:00', 'duration_min' => 45, 'status' => 'pending', 'source' => 'messenger',
            'reminder_status' => 'off', 'clash' => false, 'slot_hold' => 1, 'created_at' => '2026-12-14 08:00:00', 'updated_at' => '2026-12-14 08:00:00'];
    }

    public function test_on_a_fresh_database_a_block_has_no_service_and_the_slot_key_still_holds(): void
    {
        $this->assertTrue(Schema::hasColumn('appointments', 'hold_until'));
        $this->assertTrue(Schema::hasColumn('booking_services', 'buffer_min'));
        $this->assertSame(['id', 'appointment_id', 'at', 'by_user_id', 'by_label', 'action', 'changes'], Schema::getColumnListing('appointment_history'));

        DB::table('appointments')->insert($this->row(['service_id' => null, 'source' => 'block', 'status' => 'blocked', 'customer_name' => '']));
        $this->assertNull(DB::table('appointments')->value('service_id'));
        $this->assertSame('likha', DB::table('appointments')->value('host_key'), 'the company key column is still computed');
        try {
            DB::table('appointments')->insert($this->row());
            $this->fail('the same staff and start twice while both hold their time');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }
        DB::table('appointments')->insert($this->row(['slot_hold' => null, 'status' => 'cancelled']));
        $this->assertSame(2, DB::table('appointments')->count(), 'a cancelled row frees the time as before');
    }

    public function test_on_a_database_with_appointments_the_rows_stay_as_they_were(): void
    {
        foreach (['appointment_history', 'appointment_fields', 'appointments', 'staff_hours', 'booking_staff', 'booking_services'] as $t) Schema::dropIfExists($t);
        DB::table('migrations')->where('migration', 'like', '2026_12_17_41%')->orWhere('migration', 'like', '2026_12_20_444%')->delete();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_17_412000_create_booking_tables.php', 'database/migrations/2026_12_17_418000_add_reminded_starts_to_appointments.php']]);
        $this->assertFalse(Schema::hasColumn('appointments', 'hold_until'));
        DB::table('booking_services')->insert(['host_scope' => 'likha', 'page_key' => 'luna dental', 'page_name' => 'Luna Dental', 'name' => 'Cleaning', 'duration_min' => 45,
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('appointments')->insert($this->row());
        DB::table('appointments')->insert($this->row(['staff_id' => 2, 'status' => 'confirmed', 'reminded_starts' => '["2026-12-16 09:00"]']));
        $before = DB::table('appointments')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        Artisan::call('migrate', ['--path' => self::MIGRATIONS]);

        $after = DB::table('appointments')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        foreach ($before as $i => $row) {
            $this->assertSame($row, array_diff_key($after[$i], ['hold_until' => 1]), 'every existing value is kept');
            $this->assertNull($after[$i]['hold_until'], 'no expiry for a booking made before this release');
        }
        $this->assertSame(0, (int) DB::table('booking_services')->value('buffer_min'));
        $this->assertSame(0, DB::table('appointment_history')->count());
        // Run again: nothing to do, nothing changes.
        Artisan::call('migrate', ['--path' => self::MIGRATIONS]);
        $this->assertSame(2, DB::table('appointments')->count());
    }
}
