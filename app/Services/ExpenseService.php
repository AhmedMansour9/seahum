<?php

namespace App\Services;

use App\Enums\ExpenseCategory;
use App\Models\DeliveryMan;
use App\Models\Expense;
use App\Models\ExpenseReceipt;
use App\Models\RecurringExpense;
use App\Utils\ImageManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ExpenseService
{
    /**
     * @param array{category: string, amount: float|string, spent_on: string, note?: string|null, staff_id?: int|null, paid_from?: string|null, receipt_id?: int|null} $data
     */
    public function add(array $data, bool $repeatsMonthly, ?int $createdBy): void
    {
        $expense = [
            'category' => $data['category'],
            'amount' => $data['amount'],
            'note' => $data['note'] ?? null,
            'staff_id' => $data['staff_id'] ?? null,
            'paid_from' => $data['paid_from'] ?? null,
            'created_by' => $createdBy,
        ];
        if (!$repeatsMonthly) {
            DB::transaction(function () use ($expense, $data): void {
                $savedExpense = Expense::create([...$expense, 'spent_on' => $data['spent_on']]);
                ExpenseReceipt::whereKey($data['receipt_id'] ?? null)->whereNull('expense_id')->update(['expense_id' => $savedExpense->id]);
            });
            return;
        }

        $recurringExpense = RecurringExpense::create([
            ...$expense,
            'day_of_month' => Carbon::parse($data['spent_on'])->day,
            'next_due_on' => $data['spent_on'],
        ]);
        $this->recordDueMonths(recurringExpenseId: $recurringExpense->id);
    }

    public function delete(int $expenseId): void
    {
        $receipt = ExpenseReceipt::where('expense_id', $expenseId)->first();
        DB::transaction(function () use ($expenseId, $receipt): void {
            Expense::whereKey($expenseId)->delete();
            $receipt?->delete();
        });
        if ($receipt) {
            ImageManager::delete(ExpenseReceipt::IMAGE_DIRECTORY . '/' . $receipt->image);
        }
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

    /**
     * The delivery app accounts an expense can be for, and the closed ones that already have expenses.
     *
     * @return array<int, array{id: int, name: string, role: string}>
     */
    public function getPeople(): array
    {
        return DeliveryMan::where(fn (Builder $query) => $query->where('is_active', 1)->orWhereIn('id', Expense::whereNotNull('staff_id')->select('staff_id')))
            ->orderBy('id')
            ->get()
            ->map(fn (DeliveryMan $person): array => ['id' => $person->id, 'name' => trim($person['f_name'] . ' ' . $person['l_name']), 'role' => $person->getRawOriginal('app_role')])
            ->all();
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
                    ...$recurringExpense->only(['category', 'amount', 'note', 'staff_id', 'paid_from', 'created_by']),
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
