<?php

namespace App\Models;

use App\Enums\AppPromotionCustomerStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * A Cairo or Giza customer who bought before but never from the customer app, to be told about it on WhatsApp.
 *
 * @property int $id
 * @property string $phone last 10 digits
 * @property string|null $name
 * @property \Illuminate\Support\Carbon|null $last_delivered_at when the last delivered order was placed
 * @property int $delivered_orders_count
 * @property AppPromotionCustomerStatus|null $status
 * @property \Illuminate\Support\Carbon|null $messaged_at
 * @property int|null $handled_by delivery man app account
 * @property int|null $app_order_id first app order placed after the message
 */
class AppPromotionCustomer extends Model
{
    protected $fillable = [
        'phone',
        'name',
        'last_delivered_at',
        'delivered_orders_count',
        'status',
        'messaged_at',
        'handled_by',
        'app_order_id',
    ];

    protected function casts(): array
    {
        return [
            'last_delivered_at' => 'datetime',
            'delivered_orders_count' => 'integer',
            'status' => AppPromotionCustomerStatus::class,
            'messaged_at' => 'datetime',
            'handled_by' => 'integer',
            'app_order_id' => 'integer',
        ];
    }
}
