<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Services\WarehouseOrderService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Each delivery man's custody: what he carries now and what he still has to bring back.
 */
class WarehouseCourierCustodyTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_custody_lists_goods_out_with_each_delivery_man_and_goods_to_bring_back(): void
    {
        $deliveryMan = $this->createDeliveryMan(warehouse: null);
        $shrimp = $this->createProduct('Shrimp');
        $salmon = $this->createProduct('Salmon');
        $this->setStock(productId: $shrimp, quantity: 20);
        $this->setStock(productId: $salmon, quantity: 20);
        $outOrder = $this->createOrder(lines: [[$shrimp, 2]]);
        $canceledOrder = $this->createOrder(lines: [[$shrimp, 1], [$salmon, 3]]);
        $deliveredOrder = $this->createOrder(lines: [[$salmon, 5]]);
        DB::table('orders')->whereIn('id', [$outOrder->id, $canceledOrder->id, $deliveredOrder->id])->update(['delivery_man_id' => $deliveryMan]);
        foreach ([$outOrder, $canceledOrder, $deliveredOrder] as $order) {
            $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        }
        $this->changeOrderStatus(order: $canceledOrder, status: 'canceled');
        $this->changeOrderStatus(order: $deliveredOrder, status: 'delivered');

        $custody = app(WarehouseOrderService::class)->getCourierCustody()->sole();

        $this->assertSame($deliveryMan, $custody['delivery_man']->id);
        $this->assertSame([[$outOrder->id], [$canceledOrder->id]], [$custody['out_orders']->all(), $custody['return_orders']->all()]);
        $this->assertEqualsCanonicalizing(
            [[$shrimp, 2.0, 1.0], [$salmon, 0.0, 3.0]],
            $custody['items']->map(fn (array $item) => [$item['product_id'], $item['out'], $item['to_return']])->all(),
        );
    }
}
