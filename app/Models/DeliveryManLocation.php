<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryManLocation extends Model
{
    protected $fillable = [
        'delivery_man_id',
        'latitude',
        'longitude',
        'accuracy',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy' => 'float',
            'recorded_at' => 'datetime',
        ];
    }
}
