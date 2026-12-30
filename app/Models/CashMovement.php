<?php

namespace App\Models;

use App\Enums\CashMovementKind;
use App\Enums\CashPlace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Money that came into a place of the cash box or left it; expenses take their money from their own records.
 *
 * @property int $id
 * @property CashMovementKind $kind
 * @property CashPlace $place
 * @property float $amount Negative when the money left.
 * @property Carbon $moved_on
 * @property string|null $note
 * @property int|null $delivery_man_id Who handed the money over.
 * @property Carbon|null $collected_for Day of the delivered orders a handover pays for.
 * @property string|null $transfer_key Shared by the two sides of a transfer.
 * @property float|null $counted_amount What was really there at a count; the amount is then the difference.
 * @property int|null $supplier_id Whom the money was paid to.
 * @property int|null $order_id Order paid online; a deleted payment stays deleted.
 * @property int|null $custody_of Who holds the money, when its place is a custody.
 * @property int|null $created_by Delivery app account that recorded it.
 */
class CashMovement extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'kind',
        'place',
        'amount',
        'moved_on',
        'note',
        'delivery_man_id',
        'collected_for',
        'transfer_key',
        'counted_amount',
        'supplier_id',
        'order_id',
        'custody_of',
        'created_by',
    ];

    protected $casts = [
        'kind' => CashMovementKind::class,
        'place' => CashPlace::class,
        'amount' => 'float',
        'moved_on' => 'date:Y-m-d',
        'delivery_man_id' => 'integer',
        'collected_for' => 'date:Y-m-d',
        'counted_amount' => 'float',
        'supplier_id' => 'integer',
        'order_id' => 'integer',
        'custody_of' => 'integer',
        'created_by' => 'integer',
    ];

    public function scopeHandoversFor(Builder $query, Carbon $dateFrom, Carbon $dateTo): Builder
    {
        return $query->where('kind', CashMovementKind::Handover)
            ->whereDate('collected_for', '>=', $dateFrom->toDateString())
            ->whereDate('collected_for', '<=', $dateTo->toDateString());
    }
}
