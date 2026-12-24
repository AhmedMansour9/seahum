<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Services\WhatsAppConfirmationLogService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The warehouse supervisor sees every order, assigns delivery men and moves orders to packaging or out for delivery;
 * editing, payments, new orders and the stats stay with admin and customer service.
 */
class WarehouseSupervisorRoleTest extends TestCase
{
    private const STAFF_PREFIX = 'api/v2/delivery-man/staff/';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->boolean('is_active')->default(1);
            $table->string('app_role')->default('delivery_man');
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status')->default('confirmed');
            $table->string('order_source')->nullable();
            $table->text('shipping_address_data')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_10_29_002728_create_delivery_man_devices_table.php'))->up();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
    }

    public function test_staff_routes_give_the_supervisor_orders_status_route_order_and_assignment_but_not_editing(): void
    {
        $this->assertSame(['admin', 'customer_service', 'warehouse_supervisor'], $this->allowedRoles('orders'));
        $this->assertSame(['admin', 'customer_service', 'warehouse_supervisor'], $this->allowedRoles('update-order-status'));
        $this->assertSame(['admin', 'customer_service', 'warehouse_supervisor'], $this->allowedRoles('shortages'));
        $this->assertSame(['admin', 'customer_service', 'warehouse_supervisor'], $this->allowedRoles('available-stock'));
        $this->assertContains('delivery_man_role:admin', $this->routeMiddleware('order-activity'));
        $this->assertSame(['admin', 'customer_service'], $this->allowedRoles('order-contact'));
        $this->assertSame(['admin', 'customer_service', 'warehouse_supervisor'], $this->allowedRoles('update-order-ranks'));
        $this->assertSame(['admin', 'customer_service', 'warehouse_supervisor'], $this->allowedRoles('assign-delivery-man'));
        $this->assertSame(['admin', 'customer_service', 'warehouse_supervisor'], $this->allowedRoles('delivery-men'));
        foreach (['update-order', 'update-easy-orders-order', 'update-payment-status', 'create-order', 'update-governorate', 'update-scheduled-for'] as $editRoute) {
            $this->assertSame(['admin', 'customer_service'], $this->allowedRoles($editRoute), $editRoute);
        }
        $this->assertContains('delivery_man_role:admin', Route::getRoutes()->getByAction(\App\Http\Controllers\RestAPI\v2\delivery_man\StaffOrderController::class.'@getDashboardStats')->gatherMiddleware());
    }

    public function test_the_supervisor_is_refused_editing_and_customer_service_is_refused_assigning(): void
    {
        $supervisorToken = $this->createAccount(DeliveryManAppRole::WarehouseSupervisor);
        $customerServiceToken = $this->createAccount(DeliveryManAppRole::CustomerService);

        $this->putJson('/'.self::STAFF_PREFIX.'update-order', ['order_id' => 1], $this->authHeader($supervisorToken))->assertForbidden();
        $this->putJson('/'.self::STAFF_PREFIX.'update-payment-status', ['order_id' => 1], $this->authHeader($supervisorToken))->assertForbidden();
        $this->putJson('/'.self::STAFF_PREFIX.'assign-delivery-man', ['order_id' => 1], $this->authHeader($customerServiceToken))->assertForbidden();
    }

    public function test_the_supervisor_cannot_set_statuses_other_than_packaging_and_out_for_delivery(): void
    {
        $orderId = DB::table('orders')->insertGetId(['order_status' => 'confirmed']);

        $this->putJson('/'.self::STAFF_PREFIX.'update-order-status', ['order_id' => $orderId, 'status' => 'delivered'], $this->authHeader($this->createAccount(DeliveryManAppRole::WarehouseSupervisor)))
            ->assertForbidden()
            ->assertJson(['status' => 0]);

        $this->assertSame('confirmed', Order::findOrFail($orderId)['order_status']);
        $this->assertSame(['processing', 'out_for_delivery'], DeliveryManAppRole::WarehouseSupervisor->getAllowedOrderStatuses());
        $this->assertNull(DeliveryManAppRole::CustomerService->getAllowedOrderStatuses());
    }

    public function test_whatsapp_report_names_the_warehouse_supervisor_role(): void
    {
        $orderId = DB::table('orders')->insertGetId([]);
        $supervisor = new DeliveryMan(['f_name' => 'Mona', 'l_name' => 'Ali', 'app_role' => DeliveryManAppRole::WarehouseSupervisor->value]);

        $message = app(WhatsAppConfirmationLogService::class)->buildMessage(order: Order::findOrFail($orderId), sender: $supervisor, sentAt: Carbon::now());

        $this->assertStringContainsString('بواسطة: Mona Ali — مشرف مخزن', $message);
    }

    /**
     * @return array<int, string>
     */
    private function routeMiddleware(string $uri): array
    {
        return collect(Route::getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === self::STAFF_PREFIX.$uri)->gatherMiddleware();
    }

    /**
     * @return array<int, string>
     */
    private function allowedRoles(string $uri): array
    {
        $middleware = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === self::STAFF_PREFIX.$uri)
            ->gatherMiddleware();

        return collect($middleware)
            ->filter(fn ($name) => is_string($name) && str_starts_with($name, 'delivery_man_role:'))
            ->flatMap(fn ($name) => explode(',', Str::after($name, 'delivery_man_role:')))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function authHeader(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    private function createAccount(DeliveryManAppRole $role): string
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Staff', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return $token;
    }
}
