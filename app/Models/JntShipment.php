<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JntShipment extends Model
{
    protected $table = 'jnt_shipments';

    // Allow mass assignment for all columns (simple + reliable for internal tool tables)
    protected $guarded = [];

    protected $casts = [
        'success' => 'boolean',
        'request_payload' => 'array',
        'response_payload' => 'array',
    ];

    /** Spec 459: the length of jnt_shipments.reason (varchar(80) on the live database). */
    public const REASON_MAX = 80;

    /** Spec 459: a reason cut to the column length, so a long J&T text is kept (its start) instead of failing the write. */
    public static function reasonText(?string $reason): ?string
    {
        return $reason === null ? null : mb_substr($reason, 0, self::REASON_MAX);
    }
}
