<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 412: nav link "Bookings" -> /bookings. Amendment 412-3 (a): staff may see the Booking calendar and add and change
 * bookings by default, so every role found in nav_link_role_visibility, plus the standard ones, gets a visible row; the CEO
 * removes it per role in /owner/nav-settings (that is also what opens the page: NavAccess). The setup stays the CEO's and
 * the Owner's (BookingDesk::canSetup), whatever this map says. Only an Appointments company shows it (NavMenu).
 * When nav_links has a section column, the link goes in "Chat". The link is inactive until a company of the server is
 * an Appointments company (BusinessType::syncNav). Idempotent; down() removes the link and its rows.
 */
return new class extends Migration
{
    private const KEY = 'bookings';

    private const ROLES = ['CEO', 'Admin', 'Marketing - OIC', 'Marketing', 'Data Encoder - OIC', 'Data Encoder'];

    public function up(): void
    {
        if (!Schema::hasTable('nav_links') || !Schema::hasTable('nav_link_role_visibility')) return;
        if (DB::table('nav_links')->where('key', self::KEY)->exists()) return;

        $now = now();
        $row = [
            'key' => self::KEY,
            'label' => 'Bookings',
            'route_url' => '/bookings',
            'icon' => 'fa-solid fa-calendar-check',
            'active_pattern' => 'bookings*',
            'sort_order' => (int) DB::table('nav_links')->max('sort_order') + 1,
            // Active only while a company of the server takes appointments (BusinessType::syncNav): none at first.
            'is_active' => \App\Support\BusinessType::anyAppointments(),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('nav_links', 'section')) $row['section'] = 'Chat';
        $id = DB::table('nav_links')->insertGetId($row);

        $roles = DB::table('nav_link_role_visibility')->distinct()->pluck('role')->map(fn ($r) => trim((string) $r))->filter()->merge(self::ROLES)->unique()->values();
        DB::table('nav_link_role_visibility')->insert($roles->map(fn ($role) => [
            'nav_link_id' => $id, 'role' => $role, 'is_visible' => true, 'created_at' => $now, 'updated_at' => $now,
        ])->all());
    }

    public function down(): void
    {
        if (!Schema::hasTable('nav_links')) return;
        $link = DB::table('nav_links')->where('key', self::KEY)->first();
        if (!$link) return;
        DB::table('nav_link_role_visibility')->where('nav_link_id', $link->id)->delete();
        DB::table('nav_links')->where('id', $link->id)->delete();
    }
};
