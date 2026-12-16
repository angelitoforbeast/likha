<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Spec 412: a staff member who takes bookings on a page (e.g. a dentist): name, title, an optional site user, and the
 * services they do (`services`: ids; [] = every service of the page). Their hours are staff_hours rows (StaffHour).
 */
class BookingStaff extends Model
{
    protected $table = 'booking_staff';

    protected $fillable = ['host_scope', 'page_key', 'page_name', 'name', 'title', 'user_id', 'services', 'active', 'sort'];

    protected $casts = ['user_id' => 'integer', 'services' => 'array', 'active' => 'boolean', 'sort' => 'integer'];

    public function offers(int $serviceId): bool
    {
        $ids = array_map('intval', (array) ($this->services ?? []));

        return $ids === [] || in_array($serviceId, $ids, true);
    }

    /** "Dr. Sofia Reyes" */
    public function label(): string
    {
        return trim(trim((string) $this->title) . ' ' . (string) $this->name);
    }
}
