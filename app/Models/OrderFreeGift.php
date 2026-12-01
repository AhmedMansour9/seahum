<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A free item packed with an order by a store promotion (e.g. the gift for a first order placed from a phone).
 *
 * @property int $id
 * @property int $order_id
 * @property string $source
 * @property string $name
 */
class OrderFreeGift extends Model
{
    protected $fillable = [
        'order_id',
        'source',
        'name',
    ];

    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
