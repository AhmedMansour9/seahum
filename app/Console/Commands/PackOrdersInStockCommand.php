<?php

namespace App\Console\Commands;

use App\Services\WarehouseAutoPackingService;
use Illuminate\Console\Command;

class PackOrdersInStockCommand extends Command
{
    protected $signature = 'warehouse:pack-orders-in-stock';

    protected $description = 'Move the confirmed orders whose goods are in stock to packaging';

    public function handle(WarehouseAutoPackingService $warehouseAutoPackingService): int
    {
        if (!$warehouseAutoPackingService->isEnabled()) {
            $this->info('Automatic packaging is off.');
            return self::SUCCESS;
        }

        $this->info($warehouseAutoPackingService->packConfirmedOrdersInStock() . ' confirmed orders moved to packaging.');

        return self::SUCCESS;
    }
}
