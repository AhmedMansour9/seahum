<?php

namespace App\Models;

use App\Enums\Warehouse\WarehouseDispatchStatus;
use App\Services\WarehouseOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Items of a delivered order the customer gives back, and the new order that takes their place.
 *
 * @property int $id
 * @property int $order_id
 * @property int $exchange_order_id
 * @property float $credit_amount What the items given back are worth to the customer.
 * @property float $refund_amount What the customer gets back because the credit is more than the new order.
 * @property WarehouseDispatchStatus $return_status
 * @property array<int, float> $warehouse_quantities Product id => quantity the items given back put into the warehouse.
 * @property array<int, float>|null $returned_quantities Product id => quantity staff confirmed.
 * @property int|null $created_by The staff account of the delivery app that made the exchange.
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 */
class OrderExchange extends Model
{
    protected $fillable = [
        'order_id',
        'exchange_order_id',
        'credit_amount',
        'refund_amount',
        'return_status',
        'warehouse_quantities',
        'returned_quantities',
        'created_by',
        'resolved_by',
        'resolved_at',
    ];

    protected $casts = [
        'order_id' => 'integer',
        'exchange_order_id' => 'integer',
        'credit_amount' => 'float',
        'refund_amount' => 'float',
        'return_status' => WarehouseDispatchStatus::class,
        'warehouse_quantities' => 'array',
        'returned_quantities' => 'array',
        'created_by' => 'integer',
        'resolved_by' => 'integer',
        'resolved_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function exchangeOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'exchange_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderExchangeItem::class);
    }

    /**
     * Exchanges that took place or still will: when the new order is canceled the customer keeps the old items.
     */
    public function scopeInEffect(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->where('return_status', WarehouseDispatchStatus::Returned)
                ->orWhereHas('exchangeOrder', fn (Builder $query) => $query->whereNotIn('order_status', WarehouseOrderService::RETURN_STATUSES));
        });
    }

    public function scopeAwaitingReturn(Builder $query): Builder
    {
        return $query->where('return_status', WarehouseDispatchStatus::ReturnPending)->inEffect();
    }
}
