<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\OrderDetail;
use App\Models\WarehouseStockMovement;
use App\Services\WarehouseOrderService;
use Tests\TestCase;

/**
 * Customers add or drop items after the order left the warehouse: the stock follows the edited order straight away.
 */
class WarehouseOrderEditTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_items_added_or_removed_while_out_for_delivery_leave_or_return_straight_away(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $salmon = $this->createProduct('Salmon');
        $squid = $this->createProduct('Squid');
        $this->setStock(productId: $shrimp, quantity: 10);
        $this->setStock(productId: $salmon, quantity: 10);
        $this->setStock(productId: $squid, quantity: 10);
        $order = $this->createOrder(lines: [[$shrimp, 3], [$salmon, 2]], status: 'processing');
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        OrderDetail::where(['order_id' => $order->id, 'product_id' => $shrimp])->update(['qty' => 1]);
        OrderDetail::where(['order_id' => $order->id, 'product_id' => $salmon])->delete();
        OrderDetail::insert(['order_id' => $order->id, 'product_id' => $squid, 'qty' => 2]);
        app(WarehouseOrderService::class)->followOrderLineChanges(orderId: $order->id);

        $this->assertSame([9.0, 10.0, 8.0], [$this->stockOf(productId: $shrimp), $this->stockOf(productId: $salmon), $this->stockOf(productId: $squid)]);

        $this->changeOrderStatus(order: $order, status: 'delivered');
        $this->assertSame([9.0, 10.0, 8.0], [$this->stockOf(productId: $shrimp), $this->stockOf(productId: $salmon), $this->stockOf(productId: $squid)], 'Delivery takes nothing more.');
    }

    public function test_delivery_settles_an_edit_that_was_not_followed(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 10);
        $order = $this->createOrder(lines: [[$shrimp, 3]], status: 'processing');
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        OrderDetail::where('order_id', $order->id)->update(['qty' => 5]);

        $this->changeOrderStatus(order: $order, status: 'delivered');

        $this->assertSame(5.0, $this->stockOf(productId: $shrimp));
    }

    public function test_edits_before_dispatch_or_after_cancelation_move_nothing(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 10);
        $waitingOrder = $this->createOrder(lines: [[$shrimp, 3]], status: 'processing');
        $canceledOrder = $this->createOrder(lines: [[$shrimp, 2]], status: 'processing');
        $this->changeOrderStatus(order: $canceledOrder, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $canceledOrder, status: 'canceled');
        $movementsBefore = WarehouseStockMovement::count();

        OrderDetail::query()->update(['qty' => 1]);
        app(WarehouseOrderService::class)->followOrderLineChanges(orderId: $waitingOrder->id);
        app(WarehouseOrderService::class)->followOrderLineChanges(orderId: $canceledOrder->id);

        $this->assertSame($movementsBefore, WarehouseStockMovement::count());
        $this->assertSame(8.0, $this->stockOf(productId: $shrimp), 'The canceled order still waits for its return to be confirmed.');
    }
}
