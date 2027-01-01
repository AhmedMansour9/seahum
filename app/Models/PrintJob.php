<?php

namespace App\Models;

use App\Enums\PrintJobStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One receipt of one order, waiting for or printed by the computer of the printer.
 *
 * @property int $id
 * @property int $order_id
 * @property PrintJobStatus $status
 * @property int|null $print_station_id
 * @property int $requested_by Delivery app account that asked for it.
 * @property string|null $failure_reason
 * @property Carbon|null $claimed_at
 * @property Carbon|null $finished_at
 */
class PrintJob extends Model
{
    protected $fillable = [
        'order_id',
        'status',
        'print_station_id',
        'requested_by',
        'failure_reason',
        'claimed_at',
        'finished_at',
    ];

    protected $casts = [
        'order_id' => 'integer',
        'status' => PrintJobStatus::class,
        'print_station_id' => 'integer',
        'requested_by' => 'integer',
        'claimed_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
