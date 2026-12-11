<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Order;
use App\Models\WarehouseOrderDispatch;
use App\Services\WarehouseOrderService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every delivery app account belongs to a branch: the orders it delivers take their goods from that branch,
 * and an order only goes out for delivery once it has a delivery man.
 */
class WarehouseBranchTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_order_goods_leave_the_branch_of_its_delivery_man(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $branch = $this->createBranch(name: 'Nasr City');
        $order = $this->createOrder(lines: [[$seaBass, 2]]);
        $this->assignDeliveryMan(order: $order, deliveryManId: $this->createDeliveryMan(warehouse: $branch));

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->assertSame(-2.0, $this->stockOf(productId: $seaBass, warehouse: $branch));
        $this->assertSame(0.0, $this->stockOf(productId: $seaBass));
        $this->assertSame($branch->id, WarehouseOrderDispatch::where('order_id', $order->id)->value('warehouse_id'));
    }

    public function test_order_whose_delivery_man_has_no_branch_takes_goods_from_the_main_warehouse(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->createBranch(name: 'Nasr City');
        $order = $this->createOrder(lines: [[$seaBass, 2]]);
        $this->assignDeliveryMan(order: $order, deliveryManId: $this->createDeliveryMan(warehouse: null));

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->assertSame(-2.0, $this->stockOf(productId: $seaBass));
    }

    public function test_shortages_follow_the_branch_of_the_assigned_delivery_man(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $branch = $this->createBranch(name: 'Nasr City');
        $branchOrder = $this->createOrder(lines: [[$seaBass, 2]]);
        $this->assignDeliveryMan(order: $branchOrder, deliveryManId: $this->createDeliveryMan(warehouse: $branch));
        $unassignedOrder = $this->createOrder(lines: [[$seaBass, 1]]);

        $warehouseOrderService = app(WarehouseOrderService::class);
        $branchShortages = $warehouseOrderService->getShortages(warehouse: $branch);
        $mainShortages = $warehouseOrderService->getShortages(warehouse: $this->mainWarehouse());

        $this->assertSame([$branchOrder->id], $branchShortages->sole()['order_ids']);
        $this->assertSame([$unassignedOrder->id], $mainShortages->sole()['order_ids']);
    }

    public function test_order_cannot_go_out_for_delivery_without_a_delivery_man(): void
    {
        $order = $this->createOrder(lines: [], status: 'processing');
        $warehouseOrderService = app(WarehouseOrderService::class);

        $this->assertNotNull($warehouseOrderService->getDispatchBlockingMessage(order: $order, newStatus: 'out_for_delivery'));
        $this->assertNull($warehouseOrderService->getDispatchBlockingMessage(order: $order, newStatus: 'canceled'));

        $this->assignDeliveryMan(order: $order, deliveryManId: $this->createDeliveryMan(warehouse: null));
        $this->assertNull($warehouseOrderService->getDispatchBlockingMessage(order: $order->refresh(), newStatus: 'out_for_delivery'));

        $thirdPartyOrder = $this->createOrder(lines: [], status: 'processing');
        DB::table('orders')->where('id', $thirdPartyOrder->id)->update(['delivery_type' => 'third_party_delivery']);
        $this->assertNull($warehouseOrderService->getDispatchBlockingMessage(order: $thirdPartyOrder->refresh(), newStatus: 'out_for_delivery'));
    }

    public function test_admin_status_change_to_out_for_delivery_is_refused_without_a_delivery_man(): void
    {
        $order = $this->createOrder(lines: [], status: 'processing');

        $this->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.orders.easy-orders.status'), ['id' => $order->id, 'order_status' => 'out_for_delivery'])
            ->assertOk()
            ->assertJson(['status' => 0]);

        $this->assertSame('processing', Order::findOrFail($order->id)->order_status);
    }

    public function test_existing_in_house_delivery_accounts_start_on_the_main_warehouse(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::WAREHOUSE_MIGRATIONS, '--step' => 4])->assertSuccessful();
        $inHouseDeliveryManId = DB::table('delivery_men')->insertGetId(['seller_id' => 0]);
        $vendorDeliveryManId = DB::table('delivery_men')->insertGetId(['seller_id' => 7]);

        $this->artisan('migrate', ['--path' => self::WAREHOUSE_MIGRATIONS])->assertSuccessful();

        $this->assertSame($this->mainWarehouse()->id, (int)DB::table('delivery_men')->where('id', $inHouseDeliveryManId)->value('warehouse_id'));
        $this->assertNull(DB::table('delivery_men')->where('id', $vendorDeliveryManId)->value('warehouse_id'));
    }
}
