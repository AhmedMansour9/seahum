<?php

namespace Tests\Feature\Warehouse;

use App\Enums\Warehouse\WarehouseMovementType;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\WarehouseStockMovement;
use App\Services\WarehouseStockService;
use Tests\TestCase;

/**
 * The whole warehouse is counted on one sheet and saved at once.
 */
class WarehouseFullCountTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_a_full_count_sets_counted_products_and_leaves_the_rest(): void
    {
        $trimming = $this->createProduct('Salmon trimming');
        $shrimp = $this->createProduct('Shrimp');
        $squid = $this->createProduct('Squid');
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $trimming, quantity: 5);
        $this->setStock(productId: $shrimp, quantity: 4);
        $this->setStock(productId: $squid, quantity: 3);
        app(WarehouseStockService::class)->applyMovement(warehouseId: $this->mainWarehouse()->id, productId: $trimming, type: WarehouseMovementType::OrderOut, quantityChange: -113);
        $movementsBefore = WarehouseStockMovement::count();
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin');

        $this->post(route('admin.warehouse.full-count.save'), [
            'warehouse_id' => $this->mainWarehouse()->id,
            'counts' => [$trimming => '12', $shrimp => '4', $squid => '', $seaBass => '2.5'],
            'note' => 'Friday count',
        ])->assertRedirect(route('admin.warehouse.stock', ['warehouse_id' => $this->mainWarehouse()->id]));

        $this->assertSame(
            [12.0, 4.0, 3.0, 2.5],
            [$this->stockOf(productId: $trimming), $this->stockOf(productId: $shrimp), $this->stockOf(productId: $squid), $this->stockOf(productId: $seaBass)],
        );
        $newMovements = WarehouseStockMovement::where('id', '>', $movementsBefore)->orderBy('id')->get();
        $this->assertSame([$trimming, $seaBass], $newMovements->pluck('product_id')->all(), 'Only counts that differ leave a movement.');
        $this->assertSame([120.0, 2.5], $newMovements->map(fn ($movement) => (float)$movement->quantity)->all());
        $this->assertTrue($newMovements->every(fn ($movement) => $movement->type === WarehouseMovementType::StockCount && $movement->note === 'Friday count'));
    }

    public function test_a_count_below_zero_saves_nothing(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $squid = $this->createProduct('Squid');
        $this->setStock(productId: $shrimp, quantity: 4);
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin');

        $this->post(route('admin.warehouse.full-count.save'), [
            'warehouse_id' => $this->mainWarehouse()->id,
            'counts' => [$shrimp => '2', $squid => '-1'],
        ])->assertSessionHasErrors('counts.' . $squid);

        $this->assertSame(4.0, $this->stockOf(productId: $shrimp));
    }

    public function test_a_count_with_a_product_that_moved_after_the_sheet_was_opened_saves_nothing_and_names_it(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $squid = $this->createProduct('Squid');
        $this->setStock(productId: $shrimp, quantity: 10);
        $this->setStock(productId: $squid, quantity: 3);
        $sheetMovementId = app(WarehouseStockService::class)->getLastMovementId();
        $this->changeOrderStatus(order: $this->createOrder(lines: [[$shrimp, 2]]), status: 'out_for_delivery');
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin');

        $this->post(route('admin.warehouse.full-count.save'), [
            'warehouse_id' => $this->mainWarehouse()->id,
            'sheet_movement_id' => $sheetMovementId,
            'counts' => [$shrimp => '10', $squid => '5'],
        ])
            ->assertRedirect(route('admin.warehouse.full-count', ['warehouse_id' => $this->mainWarehouse()->id]))
            ->assertSessionHas('outdated_count', ['product_ids' => [$shrimp], 'last_movement_id' => WarehouseStockMovement::max('id')]);

        $this->assertSame([8.0, 3.0], [$this->stockOf(productId: $shrimp), $this->stockOf(productId: $squid)]);
    }

    public function test_a_movement_of_another_product_or_branch_does_not_stop_the_count(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $squid = $this->createProduct('Squid');
        $branch = $this->createBranch(name: 'Nasr City');
        $sheetMovementId = app(WarehouseStockService::class)->getLastMovementId();
        $this->setStock(productId: $squid, quantity: 3);
        app(WarehouseStockService::class)->applyMovement(warehouseId: $branch->id, productId: $shrimp, type: WarehouseMovementType::StockIn, quantityChange: 4);
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin');

        $this->post(route('admin.warehouse.full-count.save'), [
            'warehouse_id' => $this->mainWarehouse()->id,
            'sheet_movement_id' => $sheetMovementId,
            'counts' => [$shrimp => '6'],
        ])->assertSessionHas('saved_count_warehouse_id', $this->mainWarehouse()->id);

        $this->assertSame([6.0, 4.0], [$this->stockOf(productId: $shrimp), $this->stockOf(productId: $shrimp, warehouse: $branch)]);
    }

    public function test_the_count_sheet_lists_every_warehouse_product_on_one_page(): void
    {
        foreach (range(1, 30) as $productNumber) {
            $this->createProduct('Product ' . $productNumber);
        }

        $this->assertCount(30, app(WarehouseStockService::class)->getCountSheet(warehouse: $this->mainWarehouse()));
    }
}
