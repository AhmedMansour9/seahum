<?php

namespace App\Console\Commands;

use App\Services\ScheduledOrderStatusService;
use Illuminate\Console\Command;

class StartPostponedOrdersCommand extends Command
{
    protected $signature = 'orders:start-postponed';

    protected $description = 'Move the orders postponed to today (pending or confirmed) to processing';

    public function handle(ScheduledOrderStatusService $scheduledOrderStatusService): int
    {
        $this->info($scheduledOrderStatusService->startOrdersDueToday() . ' postponed orders moved to processing.');

        return self::SUCCESS;
    }
}
