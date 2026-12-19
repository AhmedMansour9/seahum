<?php

namespace Tests\Feature\Warehouse;

use App\Enums\Warehouse\WarehouseDispatchStatus;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\WarehouseOrderDispatch;
use Tests\TestCase;

/**
 * Staff confirm how much of a canceled order actually came back; the rest stays out as lost.
 */
class WarehousePartialReturnTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_only_the_quantity_that_came_back_returns_to_the_warehouse(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $salmon = $this->createProduct('Salmon');
        $this->setStock(productId: $shrimp, quantity: 10);
        $this->setStock(productId: $salmon, quantity: 10);
        $order = $this->createOrder(lines: [[$shrimp, 3], [$salmon, 2]]);
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $order, status: 'canceled');
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin');

        $this->post(route('admin.warehouse.returns.confirm', ['id' => WarehouseOrderDispatch::sole()->id]), [
            'returned' => [$shrimp => '1.5', $salmon => '9'],
        ])->assertSessionHasNoErrors();

        $this->assertSame([8.5, 10.0], [$this->stockOf(productId: $shrimp), $this->stockOf(productId: $salmon)], 'Salmon cannot come back more than went out.');
        $this->assertSame(WarehouseDispatchStatus::Returned, WarehouseOrderDispatch::sole()->status);
    }

    public function test_confirming_without_quantities_returns_everything(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 10);
        $order = $this->createOrder(lines: [[$shrimp, 3]]);
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $order, status: 'canceled');
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin');

        $this->post(route('admin.warehouse.returns.confirm', ['id' => WarehouseOrderDispatch::sole()->id]))->assertSessionHasNoErrors();

        $this->assertSame(10.0, $this->stockOf(productId: $shrimp));
    }
}
