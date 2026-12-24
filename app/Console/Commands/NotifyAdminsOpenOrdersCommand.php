<?php

namespace App\Console\Commands;

use App\Services\StaffNotificationService;
use Illuminate\Console\Command;

class NotifyAdminsOpenOrdersCommand extends Command
{
    protected $signature = 'orders:notify-admins-open-orders';

    protected $description = 'Push the admin accounts the governorates with several orders to send, and the big orders not delivered yet';

    public function handle(StaffNotificationService $staffNotificationService): int
    {
        $this->info($staffNotificationService->notifyGovernorateBatches() . ' governorates with several orders.');
        $this->info($staffNotificationService->notifyHighValueOpenOrders() . ' high value open orders.');

        return self::SUCCESS;
    }
}
