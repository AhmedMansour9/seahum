<?php

namespace App\Models;

use App\Enums\MapLinkStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * The map point of a location link, kept by the hash of the link so an edited link is looked up again by itself.
 */
class MapLinkLocation extends Model
{
    protected $fillable = [
        'link_hash',
        'status',
        'latitude',
        'longitude',
        'attempts',
        'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => MapLinkStatus::class,
            'latitude' => 'float',
            'longitude' => 'float',
            'attempts' => 'integer',
            'checked_at' => 'datetime',
        ];
    }

    public static function hashLink(string $link): string
    {
        return hash('sha256', trim($link));
    }
}
