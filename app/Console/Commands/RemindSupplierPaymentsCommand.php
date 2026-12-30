<?php

namespace App\Console\Commands;

use App\Services\ExpenseService;
use App\Services\StaffNotificationService;
use App\Services\SupplierService;
use Illuminate\Console\Command;

class RemindSupplierPaymentsCommand extends Command
{
    protected $signature = 'finance:remind-supplier-payments';

    protected $description = 'Tell the admin accounts which supplier payments are late, due today or due tomorrow';

    public function handle(SupplierService $supplierService, ExpenseService $expenseService, StaffNotificationService $staffNotificationService): int
    {
        $today = $expenseService->getToday();
        $payments = $supplierService->getPaymentsDueBy(day: $today->copy()->addDay());
        if ($payments->isNotEmpty()) {
            $staffNotificationService->notifySupplierPaymentsDue(payments: $payments, today: $today);
        }
        $this->info($payments->count() . ' suppliers to pay.');

        return self::SUCCESS;
    }
}
