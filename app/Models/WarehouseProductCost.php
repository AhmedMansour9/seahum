<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $product_id
 * @property float $unit_cost Cost of one kilogram or piece, by the product's warehouse unit.
 * @property bool $is_estimated Worked out from the selling price, not typed by staff.
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WarehouseProductCost extends Model
{
    protected $fillable = [
        'product_id',
        'unit_cost',
        'is_estimated',
        'updated_by',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'unit_cost' => 'float',
        'is_estimated' => 'boolean',
        'updated_by' => 'integer',
    ];
}
