<?php

namespace App\Console\Commands;

use App\Services\LateDeliveryService;
use Illuminate\Console\Command;

class NotifyAdminsLateOrdersCommand extends Command
{
    protected $signature = 'orders:notify-admins-late-orders {--summary : Send the summary of the day instead of the orders that just became late}';

    protected $description = 'Push the admin accounts the orders their delivery men are late with';

    public function handle(LateDeliveryService $lateDeliveryService): int
    {
        $lateCount = $this->option('summary') ? $lateDeliveryService->notifyDaySummary() : $lateDeliveryService->notifyNewLateOrders();
        $this->info($lateCount . ' late orders.');

        return self::SUCCESS;
    }
}
