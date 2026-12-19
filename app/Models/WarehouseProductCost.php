<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $product_id
 * @property float $unit_cost Cost of one kilogram or piece, by the product's warehouse unit.
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WarehouseProductCost extends Model
{
    protected $fillable = [
        'product_id',
        'unit_cost',
        'updated_by',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'unit_cost' => 'float',
        'updated_by' => 'integer',
    ];
}
