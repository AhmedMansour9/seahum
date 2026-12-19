<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\WarehouseProductCost;
use App\Services\WarehouseProductCostService;
use Tests\TestCase;

/**
 * Product costs belong to their own permission: staff who add goods do not see or set them.
 */
class WarehouseProductCostTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_staff_with_only_warehouse_access_cannot_set_costs(): void
    {
        $seaBass = $this->createProduct('Sea bass');

        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin')
            ->post(route('admin.warehouse.costs.update', ['productId' => $seaBass]), ['unit_cost' => '300'])
            ->assertRedirect(route('admin.dashboard.index'));

        $this->assertSame(0, WarehouseProductCost::count());
    }

    public function test_staff_with_cost_access_sets_and_clears_a_product_cost(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: [WarehouseProductCostService::MODULE_PERMISSION]), 'admin');

        $this->post(route('admin.warehouse.costs.update', ['productId' => $seaBass]), ['unit_cost' => '300.5'])->assertSessionHasNoErrors();
        $this->assertSame(300.5, app(WarehouseProductCostService::class)->getUnitCost(productId: $seaBass));

        $this->post(route('admin.warehouse.costs.update', ['productId' => $seaBass]), ['unit_cost' => '-1'])->assertSessionHasErrors('unit_cost');

        $this->post(route('admin.warehouse.costs.update', ['productId' => $seaBass]), ['unit_cost' => '']);
        $this->assertNull(app(WarehouseProductCostService::class)->getUnitCost(productId: $seaBass));
    }

    public function test_stock_value_counts_only_goods_in_hand_with_a_cost(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $shrimp = $this->createProduct('Shrimp');
        $squid = $this->createProduct('Squid');
        $this->setStock(productId: $seaBass, quantity: 2.5);
        $this->setStock(productId: $shrimp, quantity: 3);
        $this->setStock(productId: $squid, quantity: 1);
        $this->changeOrderStatus(order: $this->createOrder(lines: [[$squid, 4]]), status: 'out_for_delivery');
        $warehouseProductCostService = app(WarehouseProductCostService::class);
        $warehouseProductCostService->setCost(productId: $seaBass, unitCost: 300, adminId: null);
        $warehouseProductCostService->setCost(productId: $squid, unitCost: 200, adminId: null);

        $this->assertSame(['stock_value' => 750.0, 'products_without_cost' => 1], $warehouseProductCostService->getSummary());
        $this->assertSame(
            ['Shrimp', 'Sea bass', 'Squid'],
            collect($warehouseProductCostService->getCostList(searchValue: null, onlyMissingCost: false, dataLimit: 15)->items())->pluck('localized_name')->all(),
            'Products without a cost come first.',
        );
    }
}
