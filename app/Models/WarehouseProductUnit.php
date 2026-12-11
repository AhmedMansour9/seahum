<?php

namespace App\Models;

use App\Enums\Warehouse\WarehouseUnit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $product_id
 * @property WarehouseUnit $unit
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WarehouseProductUnit extends Model
{
    protected $fillable = [
        'product_id',
        'unit',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'unit' => WarehouseUnit::class,
    ];
}
