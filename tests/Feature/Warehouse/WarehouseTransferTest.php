<?php

namespace Tests\Feature\Warehouse;

use App\Enums\Warehouse\WarehouseMovementType;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\WarehouseStockMovement;
use Tests\TestCase;

/**
 * Goods move from one branch to another in one step.
 */
class WarehouseTransferTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_a_transfer_takes_goods_out_of_one_branch_and_into_the_other(): void
    {
        $nasrCity = $this->createBranch(name: 'Nasr City');
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 10);
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin');

        $this->post(route('admin.warehouse.transfer'), [
            'warehouse_id' => $this->mainWarehouse()->id,
            'to_warehouse_id' => $nasrCity->id,
            'product_id' => $shrimp,
            'quantity' => '3.5',
            'note' => 'Friday orders',
        ])->assertSessionHasNoErrors();

        $this->assertSame([6.5, 3.5], [$this->stockOf(productId: $shrimp), $this->stockOf(productId: $shrimp, warehouse: $nasrCity)]);
        $transferMovements = WarehouseStockMovement::whereIn('type', [WarehouseMovementType::TransferOut, WarehouseMovementType::TransferIn])->orderBy('id')->get();
        $this->assertSame(
            [[WarehouseMovementType::TransferOut, 'Nasr City — Friday orders'], [WarehouseMovementType::TransferIn, $this->mainWarehouse()->name . ' — Friday orders']],
            $transferMovements->map(fn ($movement) => [$movement->type, $movement->note])->all(),
        );
    }

    public function test_goods_cannot_be_transferred_to_the_same_branch(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 10);
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['warehouse']), 'admin');

        $this->post(route('admin.warehouse.transfer'), [
            'warehouse_id' => $this->mainWarehouse()->id,
            'to_warehouse_id' => $this->mainWarehouse()->id,
            'product_id' => $shrimp,
            'quantity' => '3',
        ])->assertSessionHasErrors('to_warehouse_id');

        $this->assertSame(10.0, $this->stockOf(productId: $shrimp));
    }
}
