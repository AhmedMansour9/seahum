<?php

namespace App\Console\Commands;

use App\Services\AdsBalanceService;
use App\Services\MetaAdsApiClient;
use Illuminate\Console\Command;

class CheckAdsBalanceCommand extends Command
{
    protected $signature = 'ads:check-balance';

    protected $description = 'Read the Meta ad account spend and push the admins when its prepaid balance runs low';

    public function handle(AdsBalanceService $adsBalanceService, MetaAdsApiClient $metaAdsApiClient): int
    {
        if (!$metaAdsApiClient->isConfigured()) {
            $this->info('META_ADS_ACCESS_TOKEN or META_ADS_ACCOUNT_ID is not set, nothing to check.');

            return self::SUCCESS;
        }

        $monitor = $adsBalanceService->check();
        if ($monitor->last_error) {
            $this->error($monitor->last_error);

            return self::FAILURE;
        }

        $this->info('Remaining balance: ' . ($monitor->getRemainingBalance() ?? 'not recorded yet'));

        return self::SUCCESS;
    }
}
