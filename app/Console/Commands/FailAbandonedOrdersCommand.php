<?php

namespace App\Console\Commands;

use App\Services\ScheduledOrderStatusService;
use Illuminate\Console\Command;

class FailAbandonedOrdersCommand extends Command
{
    protected $signature = 'orders:fail-abandoned {--dry-run : Only list the orders, without changing them}';

    protected $description = 'Move the open orders nobody touched for two weeks to failed to deliver';

    public function handle(ScheduledOrderStatusService $scheduledOrderStatusService): int
    {
        if ($this->option('dry-run')) {
            $orderIds = $scheduledOrderStatusService->getAbandonedOrders()->pluck('id');
            $this->info($orderIds->count() . ' abandoned orders: ' . $orderIds->implode(', '));

            return self::SUCCESS;
        }

        $this->info($scheduledOrderStatusService->failAbandonedOrders() . ' abandoned orders moved to failed.');

        return self::SUCCESS;
    }
}
