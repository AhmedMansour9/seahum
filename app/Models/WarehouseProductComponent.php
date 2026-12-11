<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One component of an offer or box: each ordered piece of the product takes this quantity of the component out of the warehouse.
 *
 * @property int $id
 * @property int $product_id
 * @property int $component_product_id
 * @property float $quantity Kilograms per ordered piece.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WarehouseProductComponent extends Model
{
    protected $fillable = [
        'product_id',
        'component_product_id',
        'quantity',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'component_product_id' => 'integer',
        'quantity' => 'float',
    ];

    public function componentProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'component_product_id')->withoutGlobalScopes();
    }
}
