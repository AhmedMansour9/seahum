<?php

namespace App\Console\Commands;

use App\Services\CashBoxService;
use App\Services\StaffNotificationService;
use Illuminate\Console\Command;

class RemindCourierCashCommand extends Command
{
    protected $signature = 'finance:remind-courier-cash';

    protected $description = 'Ask the admin accounts whether the delivery men handed over the cash of the day';

    public function handle(CashBoxService $cashBoxService, StaffNotificationService $staffNotificationService): int
    {
        $deliveryMen = $cashBoxService->getUnsettledHandovers(day: $cashBoxService->getReminderDay());
        if ($deliveryMen->isNotEmpty()) {
            $staffNotificationService->notifyUnsettledCash(deliveryMen: $deliveryMen);
        }
        $this->info($deliveryMen->count() . ' delivery men still hold cash.');

        return self::SUCCESS;
    }
}
