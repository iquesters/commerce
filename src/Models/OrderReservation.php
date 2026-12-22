<?php

namespace Iquesters\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Stock an order holds of a product (given back when it is changed or cancelled). */
class OrderReservation extends Model
{
    protected $table = 'order_reservations';

    protected $fillable = ['order_id', 'product_id', 'quantity'];

    protected $casts = ['quantity' => 'integer'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
