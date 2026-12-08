<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file of /finance/supply: a payment receipt (supply_payment_id) or an order's delivery report (supply_order_id),
 * never both.
 */
class SupplyPaymentReceipt extends Model
{
    protected $fillable = ['supply_payment_id', 'supply_order_id', 'path', 'uploaded_by'];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SupplyPayment::class, 'supply_payment_id')->withTrashed();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SupplyOrder::class, 'supply_order_id')->withTrashed();
    }
}
