<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Current quantity of one product in one warehouse, in kilograms (one ordered piece counts as one kilogram).
 * The quantity may go below zero when goods left for delivery before they were recorded as stock in.
 *
 * @property int $id
 * @property int $warehouse_id
 * @property int $product_id
 * @property float $quantity
 * @property float $low_stock_alert
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WarehouseStock extends Model
{
    protected $fillable = [
        'warehouse_id',
        'product_id',
        'quantity',
        'low_stock_alert',
    ];

    protected $casts = [
        'warehouse_id' => 'integer',
        'product_id' => 'integer',
        'quantity' => 'float',
        'low_stock_alert' => 'float',
    ];

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * Kilograms without trailing zeros: 2.5, 0.75, -3.
     */
    public static function formatQuantity(float|string|null $quantity): string
    {
        $formatted = rtrim(rtrim(number_format((float)$quantity, 3, '.', ''), '0'), '.');
        return $formatted === '-0' ? '0' : $formatted;
    }
}
