<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Spec 444: one change of a booking or a blocked time, append-only (only inserted, never changed). by_label: the user's
 * name then, or "Messenger" / "System". changes: field => [from, to] (an edit, a status), or field => value (what a new
 * booking or block was made with). Its company is its appointment's: read through the appointment only.
 */
class AppointmentHistory extends Model
{
    public const UPDATED_AT = null;
    public const CREATED_AT = null;

    protected $table = 'appointment_history';

    public $timestamps = false;

    protected $fillable = ['appointment_id', 'at', 'by_user_id', 'by_label', 'action', 'changes'];

    protected $casts = ['appointment_id' => 'integer', 'by_user_id' => 'integer', 'at' => 'datetime', 'changes' => 'array'];
}
