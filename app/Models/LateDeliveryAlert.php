<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An order the admins were told is late: with whom it was, and when it should have been delivered.
 *
 * @property int $id
 * @property int $order_id
 * @property int $delivery_man_id
 * @property \Illuminate\Support\Carbon $sent_out_at
 * @property \Illuminate\Support\Carbon $due_at
 * @property \Illuminate\Support\Carbon $created_at
 */
class LateDeliveryAlert extends Model
{
    protected $fillable = [
        'order_id',
        'delivery_man_id',
        'sent_out_at',
        'due_at',
    ];

    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'delivery_man_id' => 'integer',
            'sent_out_at' => 'datetime',
            'due_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function deliveryMan(): BelongsTo
    {
        return $this->belongsTo(DeliveryMan::class);
    }

    public function getDeliveryManName(): string
    {
        return trim($this->deliveryMan?->f_name . ' ' . $this->deliveryMan?->l_name) ?: '#' . $this->delivery_man_id;
    }
}
