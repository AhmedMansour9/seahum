<?php

namespace App\Console\Commands;

use App\Services\QuickExpenseService;
use App\Services\StaffNotificationService;
use Illuminate\Console\Command;

class AskAboutExpensesCommand extends Command
{
    protected $signature = 'finance:ask-about-expenses';

    protected $description = 'Ask each admin who spends for the shop whether an expense of the day is missing';

    public function handle(QuickExpenseService $quickExpenseService, StaffNotificationService $staffNotificationService): int
    {
        $spenders = $quickExpenseService->getSpendersToAsk();
        foreach ($spenders as $spender) {
            $staffNotificationService->askAboutExpenses(spender: $spender);
        }
        $this->info($spenders->count() . ' admins asked.');

        return self::SUCCESS;
    }
}
