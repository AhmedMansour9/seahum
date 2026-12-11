<?php

namespace App\Models;

use App\Enums\Warehouse\WarehouseMovementType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One change of a warehouse stock: positive quantity adds goods, negative takes them out.
 *
 * @property int $id
 * @property int $warehouse_id
 * @property int $product_id
 * @property WarehouseMovementType $type
 * @property float $quantity
 * @property float $balance_after
 * @property float|null $unit_cost
 * @property int|null $order_id
 * @property int|null $admin_id
 * @property string|null $note
 * @property Carbon $movement_date
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WarehouseStockMovement extends Model
{
    protected $fillable = [
        'warehouse_id',
        'product_id',
        'type',
        'quantity',
        'balance_after',
        'unit_cost',
        'order_id',
        'admin_id',
        'note',
        'movement_date',
    ];

    protected $casts = [
        'warehouse_id' => 'integer',
        'product_id' => 'integer',
        'type' => WarehouseMovementType::class,
        'quantity' => 'float',
        'balance_after' => 'float',
        'unit_cost' => 'float',
        'order_id' => 'integer',
        'admin_id' => 'integer',
        'movement_date' => 'date',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
