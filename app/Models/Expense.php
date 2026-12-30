<?php

namespace App\Models;

use App\Enums\CashPlace;
use App\Enums\ExpenseCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property ExpenseCategory $category
 * @property float $amount
 * @property Carbon $spent_on
 * @property string|null $note
 * @property int|null $recurring_expense_id
 * @property int|null $staff_id Delivery app account it was spent for; none when it is the shop's.
 * @property CashPlace|null $paid_from Null leaves the cash box alone.
 * @property int|null $created_by Delivery app account that recorded it.
 */
class Expense extends Model
{
    protected $fillable = [
        'category',
        'amount',
        'spent_on',
        'note',
        'staff_id',
        'paid_from',
        'recurring_expense_id',
        'created_by',
    ];

    protected $casts = [
        'category' => ExpenseCategory::class,
        'amount' => 'float',
        'spent_on' => 'date:Y-m-d',
        'recurring_expense_id' => 'integer',
        'staff_id' => 'integer',
        'paid_from' => CashPlace::class,
        'created_by' => 'integer',
    ];

    public function scopeSpentBetween(Builder $query, Carbon $dateFrom, Carbon $dateTo): Builder
    {
        return $query->whereDate('spent_on', '>=', $dateFrom->toDateString())->whereDate('spent_on', '<=', $dateTo->toDateString());
    }
}
