<?php

namespace App\Console\Commands;

use App\Services\ExpenseService;
use Illuminate\Console\Command;

class RecordRecurringExpensesCommand extends Command
{
    protected $signature = 'finance:record-recurring-expenses';

    protected $description = 'Record the monthly expenses whose day came';

    public function handle(ExpenseService $expenseService): int
    {
        $this->info($expenseService->recordDueRecurringExpenses() . ' monthly expenses recorded.');

        return self::SUCCESS;
    }
}
