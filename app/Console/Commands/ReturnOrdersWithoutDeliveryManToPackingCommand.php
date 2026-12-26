<?php

namespace App\Console\Commands;

use App\Services\DeliveryManAssignmentService;
use Illuminate\Console\Command;

class ReturnOrdersWithoutDeliveryManToPackingCommand extends Command
{
    protected $signature = 'orders:return-without-delivery-man-to-packing';

    protected $description = 'Move the orders out for delivery with no delivery man for an hour back to packaging';

    public function handle(DeliveryManAssignmentService $deliveryManAssignmentService): int
    {
        $this->info($deliveryManAssignmentService->returnOrdersWithoutDeliveryManToPacking() . ' orders went back to packaging.');

        return self::SUCCESS;
    }
}
