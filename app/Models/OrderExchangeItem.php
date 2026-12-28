<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item of a delivered order the customer gives back in an exchange.
 *
 * @property int $id
 * @property int $order_exchange_id
 * @property int $order_detail_id
 * @property string $name
 * @property string|null $variant
 * @property int $quantity
 */
class OrderExchangeItem extends Model
{
    protected $fillable = [
        'order_exchange_id',
        'order_detail_id',
        'name',
        'variant',
        'quantity',
    ];

    protected $casts = [
        'order_exchange_id' => 'integer',
        'order_detail_id' => 'integer',
        'quantity' => 'integer',
    ];

    public function exchange(): BelongsTo
    {
        return $this->belongsTo(OrderExchange::class, 'order_exchange_id');
    }
}
