<?php

namespace App\Models;

use App\Enums\OrderFollowUpReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reminder sent to staff to reach out to the customer of an order.
 *
 * @property int $id
 * @property int $order_id
 * @property OrderFollowUpReason $reason
 * @property \Illuminate\Support\Carbon $created_at
 */
class OrderFollowUpReminder extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'reason' => OrderFollowUpReason::class,
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
