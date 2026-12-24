<?php

namespace Tests\Feature\Warehouse;

use App\Enums\OrderSource;
use App\Services\OrderStatusUpdateService;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseProductComponentService;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Confirmed orders move to packaging by themselves, highest total first, only when their branch has everything they need.
 */
class WarehouseAutoPackingTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createWarehouseTables();
    }

    public function test_only_confirmed_orders_fully_in_stock_after_orders_being_packed_are_ready(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $salmonPack = $this->createProduct('Salmon pack 50 g');
        $salmonOffer = $this->createProduct('Salmon offer');
        app(WarehouseProductComponentService::class)->saveComponents(productId: $salmonOffer, components: [$salmonPack => 30]);
        $this->setStock(productId: $shrimp, quantity: 6);
        $this->setStock(productId: $salmonPack, quantity: 30);

        $this->createOrder(lines: [[$shrimp, 2]], status: 'processing');
        $firstShrimpOrder = $this->createOrder(lines: [[$shrimp, 3]]);
        $this->createOrder(lines: [[$shrimp, 2]]);
        $offerOrder = $this->createOrder(lines: [[$salmonOffer, 1]]);
        $orderWithUnlinkedItem = $this->createOrder(lines: [[$shrimp, 1]]);
        $this->addEasyOrdersLine(order: $orderWithUnlinkedItem, itemName: 'Unknown fish', quantity: 1);
        $smallShrimpOrder = $this->createOrder(lines: [[$shrimp, 1]]);
        $branchOrder = $this->createOrder(lines: [[$shrimp, 1]]);
        $this->assignDeliveryMan(order: $branchOrder, deliveryManId: $this->createDeliveryMan(warehouse: $this->createBranch(name: 'Nasr City')));
        $this->createOrder(lines: [[$shrimp, 1]], status: 'pending');

        $this->assertSame(
            [$firstShrimpOrder->id, $offerOrder->id, $smallShrimpOrder->id],
            app(WarehouseOrderService::class)->getConfirmedOrderIdsInStock(),
        );
    }

    public function test_a_postponed_order_waits_for_its_day_and_holds_no_stock(): void
    {
        $today = now(config('order_regions.timezone'));
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 2);
        $postponedOrder = $this->createOrder(lines: [[$shrimp, 2]]);
        $postponedOrder->forceFill(['scheduled_for' => $today->copy()->addDay()->toDateString()])->save();
        $orderDueToday = $this->createOrder(lines: [[$shrimp, 2]]);
        $orderDueToday->forceFill(['scheduled_for' => $today->toDateString()])->save();

        $this->assertSame([$orderDueToday->id], app(WarehouseOrderService::class)->getConfirmedOrderIdsInStock());
    }

    public function test_the_highest_total_with_shipping_gets_the_stock_first_and_the_older_order_when_equal(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 3);
        $cheapOrder = $this->createOrder(lines: [[$shrimp, 1]]);
        $cheapOrder->forceFill(['order_amount' => 500])->save();
        $storeOrder = $this->createOrder(lines: [[$shrimp, 1]]);
        $storeOrder->forceFill(['order_amount' => 1000])->save();
        $equalNewerOrder = $this->createOrder(lines: [[$shrimp, 1]]);
        $equalNewerOrder->forceFill(['order_amount' => 1000])->save();
        $easyOrdersOrder = $this->createOrder(lines: [[$shrimp, 1]]);
        $easyOrdersOrder->forceFill(['order_source' => OrderSource::EasyOrders, 'order_amount' => 950, 'shipping_cost' => 70])->save();

        $this->assertSame(
            [$easyOrdersOrder->id, $storeOrder->id, $equalNewerOrder->id],
            app(WarehouseOrderService::class)->getConfirmedOrderIdsInStock(),
        );
    }

    public function test_a_governorate_order_waits_for_staff_and_holds_stock_only_once_they_pack_it(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 2);
        $governorateOrder = $this->createOrder(lines: [[$shrimp, 2]]);
        $governorateOrder->forceFill(['governorate' => 'الإسكندرية'])->save();
        $cairoOrder = $this->createOrder(lines: [[$shrimp, 1]]);
        $cairoOrder->forceFill(['governorate' => 'القاهرة'])->save();
        $orderWithoutGovernorate = $this->createOrder(lines: [[$shrimp, 1]]);

        $this->assertSame([$cairoOrder->id, $orderWithoutGovernorate->id], app(WarehouseOrderService::class)->getConfirmedOrderIdsInStock());

        $governorateOrder->forceFill(['order_status' => 'processing'])->save();

        $this->assertSame([], app(WarehouseOrderService::class)->getConfirmedOrderIdsInStock());
    }

    public function test_the_command_moves_nothing_while_automatic_packaging_is_off(): void
    {
        config(['warehouse.auto_packing' => false]);
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 5);
        $this->createOrder(lines: [[$shrimp, 1]]);
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('updateStatus'));

        $this->artisan('warehouse:pack-orders-in-stock')->assertSuccessful();
    }

    public function test_the_command_moves_confirmed_orders_in_stock_to_packaging_when_on(): void
    {
        config(['warehouse.auto_packing' => true]);
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 1);
        $orderInStock = $this->createOrder(lines: [[$shrimp, 1]]);
        $this->createOrder(lines: [[$shrimp, 1]]);
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldReceive('updateStatus')
            ->once()
            ->with($orderInStock->id, 'processing')
            ->andReturn(['status' => 1, 'message' => '']));

        $this->artisan('warehouse:pack-orders-in-stock')
            ->expectsOutput('1 confirmed orders moved to packaging.')
            ->assertSuccessful();
    }
}
