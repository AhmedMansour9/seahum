<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $item_key
 * @property string $item_name
 * @property string|null $item_variant
 * @property int $product_id
 * @property float $quantity Product pieces (or kilograms) per ordered EasyOrders piece.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WarehouseEasyOrdersLink extends Model
{
    protected $fillable = [
        'item_key',
        'item_name',
        'item_variant',
        'product_id',
        'quantity',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'quantity' => 'float',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }
}
