<?php

namespace App\Console\Commands;

use App\Services\DeliveryManLocationService;
use Illuminate\Console\Command;

class PurgeDeliveryManLocationsCommand extends Command
{
    protected $signature = 'delivery-man-locations:purge
                            {--days= : Override how many days of points to keep}';

    protected $description = 'Delete all-day delivery-man tracking points older than the retention window';

    public function handle(DeliveryManLocationService $deliveryManLocationService): int
    {
        $days = $this->option('days') !== null
            ? (int) $this->option('days')
            : DeliveryManLocationService::RETENTION_DAYS;

        $deleted = $deliveryManLocationService->purgeOld($days);

        $this->info("Deleted {$deleted} location points older than {$days} days.");

        return self::SUCCESS;
    }
}
