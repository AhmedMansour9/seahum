<?php

namespace App\Console\Commands;

use App\Services\ScheduledOrderStatusService;
use Illuminate\Console\Command;

class StartPostponedOrdersCommand extends Command
{
    protected $signature = 'orders:start-postponed';

    protected $description = 'Move the pending orders postponed to today to confirmed';

    public function handle(ScheduledOrderStatusService $scheduledOrderStatusService): int
    {
        $this->info($scheduledOrderStatusService->startOrdersDueToday() . ' postponed orders moved to confirmed.');

        return self::SUCCESS;
    }
}
