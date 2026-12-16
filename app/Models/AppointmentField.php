<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Spec 412: one custom field of a booking (a row, never a column): key and value, unique per booking. */
class AppointmentField extends Model
{
    protected $table = 'appointment_fields';

    protected $fillable = ['appointment_id', 'key', 'value'];

    protected $casts = ['appointment_id' => 'integer'];
}
