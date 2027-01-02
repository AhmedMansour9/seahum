<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The computer the receipt printer is plugged into; it may only fetch and report print jobs.
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property string $signal_key Names the public file that changes when a receipt waits.
 * @property Carbon|null $last_seen_at
 * @property int $created_by Delivery app account that connected it.
 */
class PrintStation extends Model
{
    protected $fillable = [
        'name',
        'token_hash',
        'signal_key',
        'last_seen_at',
        'created_by',
    ];

    protected $hidden = [
        'token_hash',
        'signal_key',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
        'created_by' => 'integer',
    ];

    public function isOnline(): bool
    {
        return $this->last_seen_at?->gte(now()->subSeconds(config('receipt_printing.online_within_seconds'))) ?? false;
    }
}
