<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SupplyOrder extends Model
{
    use \App\Models\Concerns\BelongsToCompany; // spec 368: host_scope = the company (NULL = the default company)
    // Delete hides an order (deleted_at, deleted_by); every Eloquent read leaves hidden orders out.
    use SoftDeletes;

    protected $fillable = [
        'supplier_id', 'order_no', 'order_date', 'expected_delivery',
        'status', 'total_cost', 'notes', 'created_by',
        'delivered_at', 'counted_at', 'deleted_by',
    ];

    protected $casts = [
        'order_date'        => 'date',
        'expected_delivery' => 'date',
        'delivered_at'      => 'datetime',
        'counted_at'        => 'datetime',
        'total_cost'        => 'decimal:2',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplyOrderItem::class);
    }

    /** Delivery report files (rows of supply_payment_receipts that belong to this order). */
    public function reports(): HasMany
    {
        return $this->hasMany(SupplyPaymentReceipt::class, 'supply_order_id');
    }
}
