<?php

namespace App\Console\Commands;

use App\Services\OrderFollowUpService;
use Illuminate\Console\Command;

class SendOrderFollowUpRemindersCommand extends Command
{
    protected $signature = 'orders:send-follow-up-reminders {--summary : Tell the admins how the orders of the day were followed instead}';

    protected $description = 'Remind staff to reach out to the customers of the orders waiting for confirmation';

    public function handle(OrderFollowUpService $orderFollowUpService): int
    {
        if ($this->option('summary')) {
            $this->info($orderFollowUpService->notifyDaySummary() . ' orders in the summary.');

            return self::SUCCESS;
        }

        $this->info($orderFollowUpService->sendDueReminders() . ' reminders sent.');

        return self::SUCCESS;
    }
}
