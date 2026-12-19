<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseProductComponentService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Each branch sees its confirmed orders one by one, with offers broken into what is actually packed.
 */
class WarehousePackingListTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_the_packing_list_shows_each_waiting_order_of_the_branch_with_offers_as_components(): void
    {
        $nasrCity = $this->createBranch(name: 'Nasr City');
        $nasrCityDeliveryMan = $this->createDeliveryMan(warehouse: $nasrCity);
        $salmonPack = $this->createProduct('Salmon pack 50 g');
        $shrimp = $this->createProduct('Shrimp');
        $salmonOffer = $this->createProduct('Salmon offer');
        app(WarehouseProductComponentService::class)->saveComponents(productId: $salmonOffer, components: [$salmonPack => 30]);
        $offerOrder = $this->createOrder(lines: [[$salmonOffer, 1], [$shrimp, 2]]);
        $shrimpOrder = $this->createOrder(lines: [[$shrimp, 1]], status: 'processing');
        $nasrCityOrder = $this->createOrder(lines: [[$shrimp, 4]]);
        DB::table('orders')->where('id', $nasrCityOrder->id)->update(['delivery_man_id' => $nasrCityDeliveryMan]);
        $orderAlreadyOut = $this->createOrder(lines: [[$shrimp, 5]]);
        $this->changeOrderStatus(order: $orderAlreadyOut, status: 'out_for_delivery');

        $packingList = app(WarehouseOrderService::class)->getPackingList(warehouse: $this->mainWarehouse());

        $this->assertSame(
            [
                $offerOrder->id => [$salmonPack => 30.0, $shrimp => 2.0],
                $shrimpOrder->id => [$shrimp => 1.0],
            ],
            $packingList->mapWithKeys(fn (array $packingOrder) => [
                $packingOrder['order']->id => $packingOrder['items']->pluck('quantity', 'product_id')->sortKeys()->all(),
            ])->all(),
        );
        $this->assertSame([$nasrCityOrder->id], app(WarehouseOrderService::class)->getPackingList(warehouse: $nasrCity)->pluck('order.id')->all());
    }
}
