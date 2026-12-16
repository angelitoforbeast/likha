<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Spec 412: one range of a staff member's hours. A weekday row (0 = Sunday .. 6 = Saturday) is the default week; a date
 * row replaces the weekday rows for that date (a day off: one row with off = true and no times; other hours: its ranges).
 * A day may have several ranges (9:00-12:00 and 13:00-17:00). Times are Manila time, "HH:MM".
 */
class StaffHour extends Model
{
    protected $table = 'staff_hours';

    protected $fillable = ['staff_id', 'weekday', 'date', 'start_time', 'end_time', 'off', 'note'];

    protected $casts = ['staff_id' => 'integer', 'weekday' => 'integer', 'off' => 'boolean'];
}
