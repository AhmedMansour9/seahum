<?php

namespace App\Models;

use App\Enums\DeliveryZone;
use App\Models\Seller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Class ShippingMethod
 *
 * @property int $id
 * @property int|null $creator_id
 * @property string $creator_type
 * @property string|null $title
 * @property float $cost
 * @property string|null $duration
 * @property DeliveryZone|null $delivery_zone
 * @property bool $status
 * @property Carbon $created_at
 * @property Carbon $updated_at
 *
 * @package App\Models
 */
class ShippingMethod extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'creator_id',
        'creator_type',
        'title',
        'cost',
        'duration',
        'delivery_zone',
        'status',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'status' => 'boolean',
        'cost' => 'float',
        'delivery_zone' => DeliveryZone::class,
    ];

    public function seller():BelongsTo
    {
        return $this->belongsTo(Seller::class,'creator_id');
    }
}
