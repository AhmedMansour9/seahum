<?php

namespace App\Console\Commands;

use App\Services\DeliveryAppStaffService;
use App\Services\StaffNotificationService;
use Illuminate\Console\Command;

class RemindOrdersToPackCommand extends Command
{
    protected $signature = 'orders:remind-to-pack';

    protected $description = 'Push the admin accounts how many orders are still waiting to be packed';

    public function handle(DeliveryAppStaffService $deliveryAppStaffService, StaffNotificationService $staffNotificationService): int
    {
        $ordersByWarehouse = $deliveryAppStaffService->getPackingWarehouseCounts(filters: ['status' => 'processing']);
        $ordersCount = array_sum($ordersByWarehouse);
        if ($ordersCount > 0) {
            $staffNotificationService->notifyOrdersToPack(ordersByWarehouse: $ordersByWarehouse);
        }
        $this->info($ordersCount . ' orders to pack.');

        return self::SUCCESS;
    }
}
