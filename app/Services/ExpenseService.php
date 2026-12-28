<?php

namespace App\Services;

use App\Enums\ExpenseCategory;
use App\Models\Expense;
use App\Models\RecurringExpense;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ExpenseService
{
    /**
     * @param array{category: string, amount: float|string, spent_on: string, note?: string|null} $data
     */
    public function add(array $data, bool $repeatsMonthly, ?int $createdBy): void
    {
        $expense = [
            'category' => $data['category'],
            'amount' => $data['amount'],
            'note' => $data['note'] ?? null,
            'created_by' => $createdBy,
        ];
        if (!$repeatsMonthly) {
            Expense::create([...$expense, 'spent_on' => $data['spent_on']]);
            return;
        }

        $recurringExpense = RecurringExpense::create([
            ...$expense,
            'day_of_month' => Carbon::parse($data['spent_on'])->day,
            'next_due_on' => $data['spent_on'],
        ]);
        $this->recordDueMonths(recurringExpenseId: $recurringExpense->id);
    }

    /**
     * Records every monthly expense whose day came, also the months missed while the scheduler was down.
     */
    public function recordDueRecurringExpenses(): int
    {
        return RecurringExpense::whereDate('next_due_on', '<=', $this->getToday()->toDateString())
            ->pluck('id')
            ->sum(fn (int $recurringExpenseId): int => $this->recordDueMonths(recurringExpenseId: $recurringExpenseId));
    }

    /**
     * @return array{total: float, categories: array<int, array{category: string, amount: float}>}
     */
    public function getTotals(Carbon $dateFrom, Carbon $dateTo): array
    {
        $amounts = Expense::spentBetween(dateFrom: $dateFrom, dateTo: $dateTo)
            ->toBase()
            ->selectRaw('category, sum(amount) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        return [
            'total' => round((float)$amounts->sum(), 2),
            'categories' => collect(ExpenseCategory::cases())
                ->map(fn (ExpenseCategory $category): array => ['category' => $category->value, 'amount' => round((float)($amounts[$category->value] ?? 0), 2)])
                ->where('amount', '>', 0)
                ->sortByDesc('amount')
                ->values()
                ->all(),
        ];
    }

    public function getToday(): Carbon
    {
        return Carbon::now(config('order_regions.timezone'))->startOfDay();
    }

    /**
     * The row is locked, so a month is recorded once even when the app and the scheduler reach it together.
     */
    private function recordDueMonths(int $recurringExpenseId): int
    {
        return DB::transaction(function () use ($recurringExpenseId): int {
            $recurringExpense = RecurringExpense::lockForUpdate()->find($recurringExpenseId);
            $today = $this->getToday()->toDateString();
            $recordedCount = 0;
            while ($recurringExpense && $recurringExpense->next_due_on->toDateString() <= $today) {
                Expense::create([
                    ...$recurringExpense->only(['category', 'amount', 'note', 'created_by']),
                    'spent_on' => $recurringExpense->next_due_on->toDateString(),
                    'recurring_expense_id' => $recurringExpense->id,
                ]);
                $recurringExpense->update(['next_due_on' => $recurringExpense->getDueDateAfter(dueDate: $recurringExpense->next_due_on)->toDateString()]);
                $recordedCount++;
            }

            return $recordedCount;
        });
    }
}
