<?php

namespace App\Models;

use App\Enums\CashPlace;
use App\Enums\ExpenseCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An expense recorded by itself every month; deleting it stops the coming months and keeps the recorded ones.
 *
 * @property int $id
 * @property ExpenseCategory $category
 * @property float $amount
 * @property string|null $note
 * @property int $day_of_month The last day is used in months that are shorter.
 * @property Carbon $next_due_on
 * @property int|null $staff_id Delivery app account it was spent for; none when it is the shop's.
 * @property CashPlace|null $paid_from Null leaves the cash box alone.
 * @property int|null $created_by Delivery app account that recorded it.
 */
class RecurringExpense extends Model
{
    protected $fillable = [
        'category',
        'amount',
        'note',
        'staff_id',
        'paid_from',
        'day_of_month',
        'next_due_on',
        'created_by',
    ];

    protected $casts = [
        'category' => ExpenseCategory::class,
        'amount' => 'float',
        'day_of_month' => 'integer',
        'next_due_on' => 'date:Y-m-d',
        'staff_id' => 'integer',
        'paid_from' => CashPlace::class,
        'created_by' => 'integer',
    ];

    public function getDueDateAfter(Carbon $dueDate): Carbon
    {
        $nextMonth = $dueDate->copy()->startOfMonth()->addMonth();

        return $nextMonth->setDay(min($this->day_of_month, $nextMonth->daysInMonth));
    }
}
