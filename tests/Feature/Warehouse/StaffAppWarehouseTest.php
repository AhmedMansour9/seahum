<?php

namespace Tests\Feature\Warehouse;

use App\Enums\DeliveryManAppRole;
use App\Enums\Warehouse\WarehouseUnit;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Services\WarehouseProductComponentService;
use App\Services\WarehouseStockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The staff of the delivery man app see what the open orders lack, with the orders waiting for each product, and what is in stock.
 */
class StaffAppWarehouseTest extends TestCase
{
    use InteractsWithWarehouse;

    private const SHORTAGES_URL = '/api/v2/delivery-man/staff/shortages';
    private const MISSING_GOODS_URL = '/api/v2/delivery-man/staff/missing-goods?order_id=';
    private const AVAILABLE_STOCK_URL = '/api/v2/delivery-man/staff/available-stock';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
        if (!Schema::hasColumn('delivery_men', 'app_role')) {
            Schema::table('delivery_men', fn ($table) => $table->string('app_role')->default('delivery_man'));
        }
        (require base_path('database/migrations/2026_10_29_002728_create_delivery_man_devices_table.php'))->up();
    }

    #[TestWith([DeliveryManAppRole::Admin])]
    #[TestWith([DeliveryManAppRole::CustomerService])]
    #[TestWith([DeliveryManAppRole::WarehouseSupervisor])]
    public function test_staff_see_only_the_products_that_are_short_with_their_orders(DeliveryManAppRole $role): void
    {
        $shrimp = $this->createProduct('Shrimp', arabicName: 'جمبري');
        $salmon = $this->createProduct('Salmon');
        $this->setStock(productId: $shrimp, quantity: 1);
        $this->setStock(productId: $salmon, quantity: 5);
        $packedOrder = $this->createOrder(lines: [[$shrimp, 1]], status: 'processing');
        $waitingOrder = $this->createOrder(lines: [[$shrimp, 2], [$salmon, 1]]);

        $this->getJson(self::SHORTAGES_URL, $this->authHeader($role))
            ->assertOk()
            ->assertJsonCount(1, 'shortages')
            ->assertJsonPath('shortages.0.product_id', $shrimp)
            ->assertJsonPath('shortages.0.unit', 'kg')
            ->assertJsonPath('shortages.0.needed', 3)
            ->assertJsonPath('shortages.0.in_stock', 1)
            ->assertJsonPath('shortages.0.shortage', 2)
            ->assertJsonPath('shortages.0.orders', [
                ['id' => $waitingOrder->id, 'status' => 'confirmed'],
                ['id' => $packedOrder->id, 'status' => 'processing'],
            ]);
    }

    public function test_governorate_shortages_are_listed_apart_and_get_only_what_the_other_orders_leave(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $salmon = $this->createProduct('Salmon');
        $this->setStock(productId: $shrimp, quantity: 5);
        $cairoOrder = $this->createOrder(lines: [[$shrimp, 4], [$salmon, 1]]);
        $packedGovernorateOrder = $this->createOrder(lines: [[$salmon, 2]], status: 'processing');
        $packedGovernorateOrder->forceFill(['governorate' => 'الغربية'])->save();
        $governorateOrder = $this->createOrder(lines: [[$shrimp, 3]]);
        $governorateOrder->forceFill(['governorate' => 'الإسكندرية'])->save();

        $response = $this->getJson(self::SHORTAGES_URL . '?by_region=1', $this->authHeader(DeliveryManAppRole::Admin))
            ->assertOk()
            ->assertJsonCount(1, 'shortages')
            ->assertJsonPath('shortages.0.product_id', $salmon)
            ->assertJsonPath('shortages.0.shortage', 3)
            ->assertJsonCount(1, 'governorate_shortages')
            ->assertJsonPath('governorate_shortages.0.product_id', $shrimp)
            ->assertJsonPath('governorate_shortages.0.needed', 3)
            ->assertJsonPath('governorate_shortages.0.in_stock', 1)
            ->assertJsonPath('governorate_shortages.0.shortage', 2)
            ->assertJsonPath('governorate_shortages.0.orders', [['id' => $governorateOrder->id, 'status' => 'confirmed']]);
        $this->assertSame([$cairoOrder->id, $packedGovernorateOrder->id], array_column($response->json('shortages.0.orders'), 'id'));
    }

    public function test_governorate_orders_waiting_for_confirmation_are_counted_and_told_apart_when_asked_for(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $salmon = $this->createProduct('Salmon');
        $this->setStock(productId: $shrimp, quantity: 2);
        $confirmedOrder = $this->createOrder(lines: [[$shrimp, 3]]);
        $unconfirmedOrder = $this->createOrder(lines: [[$shrimp, 4], [$salmon, 1]], status: 'pending');
        foreach ([$confirmedOrder, $unconfirmedOrder] as $governorateOrder) {
            $governorateOrder->forceFill(['governorate' => 'الإسكندرية'])->save();
        }
        $this->createOrder(lines: [[$salmon, 9]], status: 'pending')->forceFill(['governorate' => 'القاهرة'])->save();
        $headers = $this->authHeader(DeliveryManAppRole::Admin);

        $this->getJson(self::SHORTAGES_URL . '?by_region=1', $headers)
            ->assertJsonCount(1, 'governorate_shortages')
            ->assertJsonPath('governorate_shortages.0.shortage', 1)
            ->assertJsonPath('governorate_shortages.0.unconfirmed_shortage', 0);
        $this->getJson(self::SHORTAGES_URL . '?by_region=1&with_unconfirmed=1', $headers)
            ->assertOk()
            ->assertJsonCount(0, 'shortages')
            ->assertJsonCount(2, 'governorate_shortages')
            ->assertJsonPath('governorate_shortages.0.product_id', $shrimp)
            ->assertJsonPath('governorate_shortages.0.needed', 7)
            ->assertJsonPath('governorate_shortages.0.shortage', 5)
            ->assertJsonPath('governorate_shortages.0.unconfirmed_shortage', 4)
            ->assertJsonPath('governorate_shortages.0.orders', [
                ['id' => $confirmedOrder->id, 'status' => 'confirmed'],
                ['id' => $unconfirmedOrder->id, 'status' => 'pending'],
            ])
            ->assertJsonPath('governorate_shortages.1.product_id', $salmon)
            ->assertJsonPath('governorate_shortages.1.unconfirmed_shortage', 1);
    }

    public function test_staff_see_only_the_products_in_stock_with_their_quantity_and_unit(): void
    {
        $salmon = $this->createProduct('Salmon', arabicName: 'سلمون');
        $tuna = $this->createProduct('Tuna', arabicName: 'تونة');
        $this->createProduct('Shrimp');
        $this->setStock(productId: $salmon, quantity: 2.5);
        $this->setStock(productId: $tuna, quantity: 12);
        app(WarehouseStockService::class)->setUnit(productId: $tuna, unit: WarehouseUnit::Piece);

        $response = $this->getJson(self::AVAILABLE_STOCK_URL, $this->authHeader(DeliveryManAppRole::WarehouseSupervisor))->assertOk();

        $this->assertSame(['تونة', 'سلمون'], array_column($response->json('products'), 'name'));
        $products = collect($response->json('products'))->keyBy('product_id');
        $this->assertCount(2, $products);
        $this->assertEquals([2.5, 'kg'], [$products[$salmon]['quantity'], $products[$salmon]['unit']]);
        $this->assertEquals([12, 'piece'], [$products[$tuna]['quantity'], $products[$tuna]['unit']]);
    }

    public function test_staff_are_told_what_an_order_lacks_after_the_goods_other_packing_orders_hold(): void
    {
        $shrimp = $this->createProduct('Shrimp', arabicName: 'جمبري');
        $salmon = $this->createProduct('Salmon');
        $offer = $this->createProduct('Offer');
        app(WarehouseProductComponentService::class)->saveComponents(productId: $offer, components: [$shrimp => 2]);
        $this->setStock(productId: $shrimp, quantity: 5);
        $this->setStock(productId: $salmon, quantity: 1);
        $this->createOrder(lines: [[$shrimp, 2]], status: 'processing');
        $this->createOrder(lines: [[$shrimp, 5]]);
        $shortOrder = $this->createOrder(lines: [[$offer, 2], [$salmon, 1]]);
        $coveredOrder = $this->createOrder(lines: [[$shrimp, 3]]);
        $headers = $this->authHeader(DeliveryManAppRole::CustomerService);

        $missingGoods = $this->getJson(self::MISSING_GOODS_URL . $shortOrder->id, $headers)->assertOk()->json('missing_goods');
        $this->assertCount(1, $missingGoods);
        $this->assertSame([$shrimp, 'جمبري', 'kg'], [$missingGoods[0]['product_id'], $missingGoods[0]['name'], $missingGoods[0]['unit']]);
        $this->assertEquals([4, 3], [$missingGoods[0]['needed'], $missingGoods[0]['available']]);
        $this->getJson(self::MISSING_GOODS_URL . $coveredOrder->id, $headers)->assertOk()->assertExactJson(['missing_goods' => []]);
        $this->getJson(self::MISSING_GOODS_URL . 999, $headers)->assertNotFound();
    }

    public function test_an_order_whose_goods_already_left_lacks_nothing(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $this->setStock(productId: $shrimp, quantity: 1);
        $order = $this->createOrder(lines: [[$shrimp, 1]], status: 'processing');
        $this->changeOrderStatus($order, 'out_for_delivery');

        $this->getJson(self::MISSING_GOODS_URL . $order->id, $this->authHeader(DeliveryManAppRole::Admin))->assertOk()->assertExactJson(['missing_goods' => []]);
    }

    public function test_the_admin_order_page_gets_the_same_missing_goods(): void
    {
        $shrimp = $this->createProduct('Shrimp');
        $order = $this->createOrder(lines: [[$shrimp, 2]]);

        $this->actingAs($this->createAdmin(), 'admin')
            ->getJson(route('admin.orders.missing-goods', $order->id))
            ->assertOk()
            ->assertJsonCount(1, 'missing_goods')
            ->assertJsonPath('missing_goods.0.product_id', $shrimp);
    }

    public function test_delivery_men_are_refused(): void
    {
        $this->getJson(self::MISSING_GOODS_URL . 1, $this->authHeader(DeliveryManAppRole::DeliveryMan))->assertForbidden();
        $this->getJson(self::AVAILABLE_STOCK_URL, $this->authHeader(DeliveryManAppRole::DeliveryMan))->assertForbidden();
        $this->getJson(self::SHORTAGES_URL, $this->authHeader(DeliveryManAppRole::DeliveryMan))->assertForbidden();
    }

    /**
     * @return array<string, string>
     */
    private function authHeader(DeliveryManAppRole $role): array
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Staff', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return ['Authorization' => 'Bearer ' . $token];
    }
}
