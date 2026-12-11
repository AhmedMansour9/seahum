<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A place that physically holds goods (the main warehouse or a branch fridge).
 * Orders that leave for delivery take their goods from the branch of their delivery man, else from the main warehouse.
 *
 * @property int $id
 * @property string $name
 * @property bool $is_main
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Warehouse extends Model
{
    protected $fillable = [
        'name',
        'is_main',
    ];

    protected $casts = [
        'is_main' => 'boolean',
    ];

    public function stocks(): HasMany
    {
        return $this->hasMany(WarehouseStock::class);
    }

    public function deliveryMen(): HasMany
    {
        return $this->hasMany(DeliveryMan::class);
    }

    public function scopeMain(Builder $query): Builder
    {
        return $query->where('is_main', true);
    }
}
