<?php

namespace App\Models;

use App\Enums\Warehouse\WarehouseDispatchStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Records that an order's goods were taken out of a warehouse, so it happens once,
 * and whether they came back after the order was canceled or returned.
 *
 * @property int $id
 * @property int $order_id
 * @property int $warehouse_id
 * @property WarehouseDispatchStatus $status
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WarehouseOrderDispatch extends Model
{
    protected $fillable = [
        'order_id',
        'warehouse_id',
        'status',
        'resolved_by',
        'resolved_at',
    ];

    protected $casts = [
        'order_id' => 'integer',
        'warehouse_id' => 'integer',
        'status' => WarehouseDispatchStatus::class,
        'resolved_by' => 'integer',
        'resolved_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
