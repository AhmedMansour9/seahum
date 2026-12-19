<?php

namespace Tests\Feature\Warehouse;

use App\Enums\Warehouse\WarehouseMovementType;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Warehouse;
use App\Models\WarehouseOrderDispatch;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseProductCostService;
use App\Services\WarehouseProfitReportService;
use App\Services\WarehouseStockService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Profit of delivered orders and the value of what was lost, at the fixed product costs.
 */
class WarehouseProfitReportTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_report_gives_profit_per_delivered_order_and_the_losses_of_the_period(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $sauce = $this->createProduct('Sauce');
        $costService = app(WarehouseProductCostService::class);
        $costService->setCost(productId: $shrimp, unitCost: 300, adminId: null);
        $this->setStock(productId: $shrimp, quantity: 20);
        $this->setStock(productId: $sauce, quantity: 20);
        Warehouse::query()->update(['created_at' => now()->subMonth()]);

        $deliveredOrder = $this->createOrder(lines: [[$shrimp, 2]]);
        DB::table('order_details')->where('order_id', $deliveredOrder->id)->update(['price' => 450, 'discount' => 50]);
        DB::table('orders')->where('id', $deliveredOrder->id)->update(['discount_amount' => 20]);
        $this->changeOrderStatus(order: $deliveredOrder, status: 'delivered');

        $orderWithoutCost = $this->createOrder(lines: [[$sauce, 1]]);
        DB::table('order_details')->where('order_id', $orderWithoutCost->id)->update(['price' => 100]);
        $this->changeOrderStatus(order: $orderWithoutCost, status: 'delivered');

        $canceledOrder = $this->createOrder(lines: [[$shrimp, 3]]);
        $this->changeOrderStatus(order: $canceledOrder, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $canceledOrder, status: 'canceled');
        app(WarehouseOrderService::class)->confirmReturn(dispatch: WarehouseOrderDispatch::where('order_id', $canceledOrder->id)->sole(), adminId: null, returnedQuantities: [$shrimp => 2]);

        $stockService = app(WarehouseStockService::class);
        $stockService->recordWaste(warehouse: $this->mainWarehouse(), productId: $shrimp, quantity: 0.5, note: null, adminId: null);
        $stockService->recordStockCount(warehouse: $this->mainWarehouse(), productId: $shrimp, countedQuantity: 12, note: null, adminId: null);

        $report = app(WarehouseProfitReportService::class)->getReport(fromDate: now()->startOfMonth(), toDate: now());

        $this->assertSame([
            'orders' => 2,
            'sales' => 930.0,
            'cost' => 600.0,
            'profit' => 330.0,
            'margin' => 35.5,
            'orders_missing_cost' => 1,
            'waste' => 150.0,
            'lost_returns' => 300.0,
            'count_shortage' => 1350.0,
        ], $report['summary']);
        $this->assertSame(
            [[$orderWithoutCost->id, 100.0, 0.0, true], [$deliveredOrder->id, 830.0, 600.0, false]],
            collect($report['orders']->items())->map(fn (array $order) => [$order['id'], $order['sales'], $order['cost'], $order['is_missing_cost']])->all(),
        );
    }

    public function test_only_cost_staff_can_open_the_report(): void
    {
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin');

        $this->get(route('admin.warehouse.costs.report'))->assertRedirect(route('admin.dashboard.index'));
    }
}
