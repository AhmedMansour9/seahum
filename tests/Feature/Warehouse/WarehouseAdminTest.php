<?php

namespace Tests\Feature\Warehouse;

use App\Enums\Warehouse\WarehouseMovementType;
use App\Enums\Warehouse\WarehouseUnit;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockMovement;
use App\Services\WarehouseProductCostService;
use App\Services\WarehouseStockService;
use Tests\TestCase;

class WarehouseAdminTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_the_ain_shams_branch_is_the_main_warehouse_from_the_start(): void
    {
        $this->assertSame('فرع عين شمس', $this->mainWarehouse()->name);
    }

    public function test_packed_products_are_counted_in_pieces_and_left_out_of_the_kilogram_total(): void
    {
        $caviarTin = $this->createProduct('Caviar 50 g');
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $caviarTin, quantity: 20);
        $this->setStock(productId: $shrimp, quantity: 3.5);

        $this->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.warehouse.unit'), ['product_id' => $caviarTin, 'unit' => WarehouseUnit::Piece->value])
            ->assertSessionHasNoErrors();

        $warehouseStockService = app(WarehouseStockService::class);
        $units = collect($warehouseStockService->getStockList(warehouse: $this->mainWarehouse())->items())->pluck('warehouse_unit', 'id');
        $this->assertSame(WarehouseUnit::Piece->value, $units[$caviarTin]);
        $this->assertSame(WarehouseUnit::Kilogram->value, $units[$shrimp]);
        $this->assertSame(3.5, $warehouseStockService->getSummary(warehouse: $this->mainWarehouse())['total_kilograms']);
    }

    public function test_stock_list_shows_and_searches_the_arabic_product_name(): void
    {
        session(['local' => 'eg']);
        $this->createProduct('Black Russian Caviar 50g', arabicName: 'كافيار روسي أسود 50 جرام');
        $this->createProduct('Sardines', arabicName: 'سردين');

        $products = app(WarehouseStockService::class)->getStockList(warehouse: $this->mainWarehouse(), searchValue: 'كافيار')->items();

        $this->assertCount(1, $products);
        $this->assertSame('كافيار روسي أسود 50 جرام', $products[0]->localized_name);
    }

    public function test_unit_must_be_kilogram_or_piece(): void
    {
        $caviarTin = $this->createProduct('Caviar 50 g');

        $this->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.warehouse.unit'), ['product_id' => $caviarTin, 'unit' => 'box'])
            ->assertSessionHasErrors('unit');
    }

    public function test_admin_adds_goods_with_their_date_and_the_product_cost_is_recorded_on_its_own(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $admin = $this->createAdmin();
        app(WarehouseProductCostService::class)->setCost(productId: $seaBass, unitCost: 320, adminId: null);

        $this->actingAs($admin, 'admin')
            ->from(route('admin.warehouse.stock'))
            ->post(route('admin.warehouse.stock-in'), [...$this->stockInPayload(productId: $seaBass, quantity: '2.5'), 'unit_cost' => '999'])
            ->assertRedirect(route('admin.warehouse.stock'));
        $this->actingAs($admin, 'admin')
            ->post(route('admin.warehouse.stock-in'), $this->stockInPayload(productId: $seaBass, quantity: '1.25'));

        $this->assertSame(3.75, $this->stockOf(productId: $seaBass));
        $movement = WarehouseStockMovement::orderBy('id')->first();
        $this->assertSame(
            [WarehouseMovementType::StockIn, 2.5, 2.5, 320.0, $admin->id, '2026-12-01', 'From the market'],
            [$movement->type, $movement->quantity, $movement->balance_after, $movement->unit_cost, $movement->admin_id, $movement->movement_date->toDateString(), $movement->note],
        );
    }

    public function test_stock_in_rejects_empty_quantities_and_future_dates(): void
    {
        $seaBass = $this->createProduct('Sea bass');

        $this->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.warehouse.stock-in'), ['movement_date' => now()->addDay()->toDateString(), 'quantity' => '0'] + $this->stockInPayload(productId: $seaBass, quantity: '0'))
            ->assertSessionHasErrors(['quantity', 'movement_date']);

        $this->assertSame(0, WarehouseStockMovement::count());
    }

    public function test_waste_takes_goods_out_and_a_count_sets_the_counted_quantity(): void
    {
        $seaBass = $this->createProduct('Sea bass');
        $this->setStock(productId: $seaBass, quantity: 10);
        $admin = $this->createAdmin();
        $warehouseId = $this->mainWarehouse()->id;

        $this->actingAs($admin, 'admin')->post(route('admin.warehouse.adjust'), [
            'warehouse_id' => $warehouseId, 'product_id' => $seaBass, 'adjustment_type' => 'waste', 'quantity' => '1.5', 'note' => 'Spoiled',
        ])->assertSessionHasNoErrors();
        $this->assertSame(8.5, $this->stockOf(productId: $seaBass));

        $this->actingAs($admin, 'admin')->post(route('admin.warehouse.adjust'), [
            'warehouse_id' => $warehouseId, 'product_id' => $seaBass, 'adjustment_type' => 'stock_count', 'quantity' => '7',
        ])->assertSessionHasNoErrors();
        $this->assertSame(7.0, $this->stockOf(productId: $seaBass));

        $this->assertSame(
            [[WarehouseMovementType::Waste, -1.5], [WarehouseMovementType::StockCount, -1.5]],
            WarehouseStockMovement::where('type', '!=', WarehouseMovementType::StockIn)->orderBy('id')->get()->map(fn ($movement) => [$movement->type, $movement->quantity])->all(),
        );
    }

    public function test_admin_sets_the_low_stock_alert(): void
    {
        $seaBass = $this->createProduct('Sea bass');

        $this->actingAs($this->createAdmin(), 'admin')->post(route('admin.warehouse.low-stock-alert'), [
            'warehouse_id' => $this->mainWarehouse()->id, 'product_id' => $seaBass, 'low_stock_alert' => '3',
        ])->assertSessionHasNoErrors();

        $this->assertSame(3.0, WarehouseStock::where('product_id', $seaBass)->sole()->low_stock_alert);
    }

    public function test_a_new_main_warehouse_replaces_the_old_one(): void
    {
        $branch = $this->mainWarehouse();

        $this->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.warehouse.warehouses.add'), ['name' => 'Main warehouse', 'is_main' => 1])
            ->assertRedirect(route('admin.warehouse.warehouses'));

        $this->assertSame('Main warehouse', $this->mainWarehouse()->name);
        $this->assertFalse($branch->fresh()->is_main);
    }

    public function test_the_only_main_warehouse_stays_main(): void
    {
        $branch = $this->mainWarehouse();

        $this->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.warehouse.warehouses.update', ['id' => $branch->id]), ['name' => 'Ain Shams'])
            ->assertRedirect(route('admin.warehouse.warehouses'));

        $this->assertSame(['Ain Shams', true], [$branch->fresh()->name, $branch->fresh()->is_main]);
    }

    public function test_only_staff_with_warehouse_access_can_change_the_stock(): void
    {
        $seaBass = $this->createProduct('Sea bass');

        $this->post(route('admin.warehouse.stock-in'), $this->stockInPayload(productId: $seaBass, quantity: '2'))->assertNotFound();
        $this->actingAs($this->createAdmin(adminRoleId: 2, moduleAccess: ['orders']), 'admin')
            ->post(route('admin.warehouse.stock-in'), $this->stockInPayload(productId: $seaBass, quantity: '2'))
            ->assertRedirect(route('admin.dashboard.index'));

        $this->assertSame(0, WarehouseStockMovement::count());
        $this->assertSame(1, Warehouse::count());
    }

    private function stockInPayload(int $productId, string $quantity): array
    {
        return [
            'warehouse_id' => $this->mainWarehouse()->id,
            'product_id' => $productId,
            'quantity' => $quantity,
            'movement_date' => '2026-12-01',
            'note' => 'From the market',
        ];
    }
}
