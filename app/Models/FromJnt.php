<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FromJnt extends Model
{
    // Adjust kung iba talaga table name mo
    protected $table = 'from_jnts';

    protected $fillable = [
        'waybill_number',
        'host_scope', // spec 368c amendment 1: the company (NULL = the server's own company)
        'sender',
        'cod',
        'status',
        'item_name',
        'submission_time',
        'receiver',
        'receiver_cellphone',
        'signingtime',
        'remarks',
        'province',
        'city',
        'barangay',
        'total_shipping_cost',
        'rts_reason',
        'address',
        'sender_phone',
        'item_weight',
        'valuation_fee',
        'payment_method',
        'status_logs',
    ];

    protected $casts = [
        'submission_time'     => 'datetime',
        'signingtime'         => 'datetime',
        'total_shipping_cost' => 'decimal:2',
        'status_logs'         => 'array',
    ];
}
