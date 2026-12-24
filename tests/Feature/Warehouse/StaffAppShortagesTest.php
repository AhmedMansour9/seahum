<?php

namespace Tests\Feature\Warehouse;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The staff of the delivery man app see what the open orders lack, with the orders waiting for each product.
 */
class StaffAppShortagesTest extends TestCase
{
    use InteractsWithWarehouse;

    private const SHORTAGES_URL = '/api/v2/delivery-man/staff/shortages';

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

    public function test_delivery_men_are_refused(): void
    {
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
