<?php

namespace App\Console\Commands;

use App\Services\AppPromotionCustomerListService;
use App\Services\AppPromotionService;
use Illuminate\Console\Command;

class RefreshAppPromotionCustomersCommand extends Command
{
    protected $signature = 'app-promotion:refresh-customers';

    protected $description = 'Update the customers to tell about the customer app, and which of them ordered from it';

    public function handle(AppPromotionService $appPromotionService, AppPromotionCustomerListService $appPromotionCustomerListService): int
    {
        if (!$appPromotionService->isRunning()) {
            $this->info('The free delivery offer of the app is not running.');

            return self::SUCCESS;
        }

        $this->info($appPromotionCustomerListService->refresh() . ' customers waiting for the message.');

        return self::SUCCESS;
    }
}
