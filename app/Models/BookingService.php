<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Spec 412: a service an Appointments page offers (e.g. Dental cleaning): its length, price, colour on the calendar and the
 * custom fields a booking of it asks (`fields`: [{key, label}]). Per company (host_scope, NULL = the server's company)
 * and page (page_key = Company::pageKey). A service is never deleted while bookings name it: it is turned off. Spec 444:
 * buffer_min, the minutes kept free after it (0 = none).
 */
class BookingService extends Model
{
    protected $table = 'booking_services';

    protected $fillable = ['host_scope', 'page_key', 'page_name', 'name', 'duration_min', 'buffer_min', 'price', 'color', 'active', 'sort', 'fields', 'created_by', 'updated_by'];

    protected $casts = ['duration_min' => 'integer', 'buffer_min' => 'integer', 'price' => 'float', 'active' => 'boolean', 'sort' => 'integer', 'fields' => 'array'];
}
