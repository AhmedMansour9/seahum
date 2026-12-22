<?php

namespace Tests\Feature\Warehouse;

use App\Enums\Warehouse\WarehouseDispatchStatus;
use App\Enums\Warehouse\WarehouseMovementType;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Warehouse;
use App\Models\WarehouseOrderDispatch;
use App\Models\WarehouseStockMovement;
use App\Services\WarehouseOrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The warehouse follows order statuses: goods leave when an order goes out for delivery and come back
 * only when staff confirm the return of a canceled or returned order.
 */
class WarehouseOrderFlowTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_out_for_delivery_takes_the_order_goods_out_of_the_main_warehouse_once(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $seaBass, quantity: 5);
        $order = $this->createOrder(lines: [[$seaBass, 2], [$seaBass, 1], [$shrimp, 1]]);

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $order, status: 'delivered');

        $this->assertSame(2.0, $this->stockOf(productId: $seaBass));
        $this->assertSame(-1.0, $this->stockOf(productId: $shrimp), 'Goods bought from the market without a stock in leave the stock below zero.');
        $this->assertSame(2, WarehouseStockMovement::where(['order_id' => $order->id, 'type' => WarehouseMovementType::OrderOut])->count());
        $this->assertSame(WarehouseDispatchStatus::Dispatched, WarehouseOrderDispatch::where('order_id', $order->id)->sole()->status);
    }

    public function test_confirmed_order_does_not_touch_the_warehouse(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $seaBass, quantity: 5);
        $order = $this->createOrder(lines: [[$seaBass, 2]], status: 'pending');

        $this->changeOrderStatus(order: $order, status: 'confirmed');
        $this->changeOrderStatus(order: $order, status: 'processing');

        $this->assertSame(5.0, $this->stockOf(productId: $seaBass));
        $this->assertSame(0, WarehouseOrderDispatch::count());
    }

    public function test_canceled_order_waits_for_staff_before_its_goods_come_back(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $seaBass, quantity: 5);
        $order = $this->createOrder(lines: [[$seaBass, 2]]);
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->changeOrderStatus(order: $order, status: 'canceled');

        $dispatch = WarehouseOrderDispatch::where('order_id', $order->id)->sole();
        $this->assertSame(WarehouseDispatchStatus::ReturnPending, $dispatch->status);
        $this->assertSame(3.0, $this->stockOf(productId: $seaBass));
        $this->assertSame(1, app(WarehouseOrderService::class)->countPendingReturns());

        $admin = $this->createAdmin();
        $this->actingAs($admin, 'admin')
            ->post(route('admin.warehouse.returns.confirm', ['id' => $dispatch->id]))
            ->assertRedirect(route('admin.warehouse.returns'));
        $this->actingAs($admin, 'admin')->post(route('admin.warehouse.returns.confirm', ['id' => $dispatch->id]));

        $this->assertSame(5.0, $this->stockOf(productId: $seaBass), 'Confirming twice puts the goods back only once.');
        $this->assertSame(WarehouseDispatchStatus::Returned, $dispatch->fresh()->status);
        $this->assertSame($admin->id, WarehouseStockMovement::where('type', WarehouseMovementType::OrderReturn)->sole()->admin_id);
    }

    public function test_goods_that_did_not_come_back_stay_out_of_the_warehouse(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $seaBass, quantity: 5);
        $order = $this->createOrder(lines: [[$seaBass, 2]]);
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $order, status: 'returned');
        $dispatch = WarehouseOrderDispatch::where('order_id', $order->id)->sole();

        $this->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.warehouse.returns.not-returned', ['id' => $dispatch->id]))
            ->assertRedirect(route('admin.warehouse.returns'));

        $this->assertSame(3.0, $this->stockOf(productId: $seaBass));
        $this->assertSame(WarehouseDispatchStatus::NotReturned, $dispatch->fresh()->status);
        $this->assertSame(0, app(WarehouseOrderService::class)->countPendingReturns());
    }

    public function test_order_sent_out_again_before_its_return_was_confirmed_is_not_taken_twice(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $seaBass, quantity: 5);
        $order = $this->createOrder(lines: [[$seaBass, 2]]);

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $order, status: 'canceled');
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->assertSame(3.0, $this->stockOf(productId: $seaBass));
        $this->assertSame(WarehouseDispatchStatus::Dispatched, WarehouseOrderDispatch::where('order_id', $order->id)->sole()->status);
    }

    public function test_postponed_order_waits_for_its_goods_then_is_packed_and_taken_out_again(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $seaBass, quantity: 5);
        $order = $this->createOrder(lines: [[$seaBass, 2]]);
        $orderService = app(WarehouseOrderService::class);
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->changeOrderStatus(order: $order, status: 'processing');

        $this->assertSame(3.0, $this->stockOf(productId: $seaBass));
        $this->assertSame(1, $orderService->countPendingReturns());

        $orderService->confirmReturn(dispatch: WarehouseOrderDispatch::sole(), adminId: null);

        $this->assertSame(5.0, $this->stockOf(productId: $seaBass));
        $this->assertSame([$order->id], $orderService->getPackingList(warehouse: $this->mainWarehouse())->pluck('order.id')->all());

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->assertSame(3.0, $this->stockOf(productId: $seaBass));
    }

    public function test_orders_postponed_before_this_was_followed_are_put_with_the_returns_to_confirm(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $postponedOrder = $this->createOrder(lines: [[$seaBass, 2]]);
        $orderOnTheWay = $this->createOrder(lines: [[$seaBass, 1]]);
        $this->changeOrderStatus(order: $postponedOrder, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $orderOnTheWay, status: 'out_for_delivery');
        DB::table('orders')->where('id', $postponedOrder->id)->update(['order_status' => 'processing']);

        (require database_path('migrations/2026_12_23_100000_mark_postponed_orders_as_return_pending.php'))->up();

        $this->assertSame([$postponedOrder->id], WarehouseOrderDispatch::where('status', WarehouseDispatchStatus::ReturnPending)->pluck('order_id')->all());
    }

    public function test_order_sent_out_again_after_its_goods_came_back_is_taken_again(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $seaBass, quantity: 5);
        $order = $this->createOrder(lines: [[$seaBass, 2]]);
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $order, status: 'canceled');
        app(WarehouseOrderService::class)->confirmReturn(dispatch: WarehouseOrderDispatch::sole(), adminId: null);

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->assertSame(3.0, $this->stockOf(productId: $seaBass));
    }

    public function test_order_delivered_straight_away_is_taken_out_but_orders_older_than_the_warehouse_are_not(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $seaBass, quantity: 5);
        $newOrder = $this->createOrder(lines: [[$seaBass, 1]]);
        $orderOnItsWayBeforeLaunch = $this->createOrder(lines: [[$seaBass, 2]], status: 'out_for_delivery', createdAt: now()->subDays(2)->toDateTimeString());
        Warehouse::query()->update(['created_at' => now()->subDay()]);

        $this->changeOrderStatus(order: $newOrder, status: 'delivered');
        $this->changeOrderStatus(order: $orderOnItsWayBeforeLaunch, status: 'delivered');

        $this->assertSame(4.0, $this->stockOf(productId: $seaBass));
        $this->assertFalse(WarehouseOrderDispatch::where('order_id', $orderOnItsWayBeforeLaunch->id)->exists());
    }

    public function test_a_warehouse_failure_never_blocks_the_order_status_change(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $order = $this->createOrder(lines: [[$seaBass, 2]]);
        Schema::drop('warehouse_order_dispatches');

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->assertSame('out_for_delivery', $order->fresh()->order_status);
    }

    public function test_status_change_inside_a_rolled_back_transaction_does_not_move_goods(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $seaBass, quantity: 5);
        $order = $this->createOrder(lines: [[$seaBass, 2]]);

        DB::beginTransaction();
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        DB::rollBack();

        $this->assertSame(5.0, $this->stockOf(productId: $seaBass));
    }

    public function test_shortages_compare_confirmed_orders_with_the_main_warehouse(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $seaBass, quantity: 4);
        $firstOrder = $this->createOrder(lines: [[$seaBass, 3], [$shrimp, 2]]);
        $secondOrder = $this->createOrder(lines: [[$seaBass, 2]], status: 'processing');
        $this->createOrder(lines: [[$seaBass, 10]], status: 'pending');
        $this->createOrder(lines: [[$shrimp, 10]], status: 'delivered');

        $shortages = app(WarehouseOrderService::class)->getShortages(warehouse: $this->mainWarehouse())->keyBy('product_id');

        $this->assertSame(
            ['needed' => 5.0, 'in_stock' => 4.0, 'shortage' => 1.0, 'order_ids' => [$firstOrder->id, $secondOrder->id]],
            collect($shortages[$seaBass])->only(['needed', 'in_stock', 'shortage', 'order_ids'])->all(),
        );
        $this->assertSame(2.0, $shortages[$shrimp]['shortage']);
        $this->assertSame([$shrimp, $seaBass], $shortages->keys()->all(), 'The biggest shortage comes first.');
    }
}
