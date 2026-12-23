<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Enums\OrderSource;
use App\Models\BusinessSetting;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Services\StaffNotificationService;
use App\Utils\OrderManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class StaffNotificationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('is_active')->default(1);
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_guest')->default(1);
            $table->decimal('shipping_cost', 40, 20)->default(0);
            $table->decimal('discount_amount', 40, 20)->default(0);
            $table->text('shipping_address_data')->nullable();
            $table->string('order_type')->default('default_type');
            $table->timestamps();
        });
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->longText('product_details')->nullable();
            $table->integer('qty')->default(1);
            $table->decimal('price', 40, 20)->default(0);
            $table->decimal('tax', 40, 20)->default(0);
            $table->decimal('discount', 40, 20)->default(0);
            $table->string('tax_model')->nullable();
            $table->string('variant')->nullable();
            $table->timestamps();
        });
        Schema::create('storages', function (Blueprint $table) {
            $table->id();
            $table->string('data_type');
            $table->string('data_id', 100)->index();
            $table->string('key')->nullable();
            $table->string('value')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_11_07_180000_add_order_source_to_orders_table.php'))->up();
        (require base_path('database/migrations/2026_11_08_100000_add_app_role_to_delivery_men_table.php'))->up();
        BusinessSetting::insert(['type' => 'currency_model', 'value' => 'single_currency']);
    }

    public function test_new_order_is_pushed_to_active_admin_and_customer_service_accounts_only(): void
    {
        $adminId = $this->createAccount(role: DeliveryManAppRole::Admin);
        $customerServiceId = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $this->createAccount(role: DeliveryManAppRole::DeliveryMan);
        $this->createAccount(role: DeliveryManAppRole::Admin, isActive: false);
        $order = $this->createOrder(source: OrderSource::EasyOrders);

        $notifiedIds = [];
        $service = Mockery::mock(StaffNotificationService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('sendPushNotificationToDeliveryManDevices')
            ->andReturnUsing(function (DeliveryMan $deliveryMan, array $data) use (&$notifiedIds, $order) {
                $notifiedIds[] = $deliveryMan->id;
                $this->assertSame(StaffNotificationService::NEW_ORDER_TYPE, $data['type']);
                $this->assertSame($order->id, $data['order_id']);
            });

        $service->notifyNewOrder(order: $order);

        $this->assertEqualsCanonicalizing([$adminId, $customerServiceId], $notifiedIds);
    }

    public function test_notification_text_has_order_number_source_total_and_customer(): void
    {
        $order = $this->createOrder(source: OrderSource::EasyOrders);

        $data = app(StaffNotificationService::class)->getNewOrderNotificationData(order: $order);

        $this->assertSame('طلب جديد #' . $order->id, $data['title']);
        $this->assertSame('إيزي أوردرز • 810.00 ج.م • Mona Adel', $data['description']);
    }

    public function test_notification_title_names_the_governorate_of_orders_outside_greater_cairo(): void
    {
        $service = app(StaffNotificationService::class);
        $order = $this->createOrder(source: OrderSource::Website);

        $order['governorate'] = 'الإسكندرية';
        $this->assertSame('طلب جديد #' . $order->id . ' 📍 الإسكندرية', $service->getNewOrderNotificationData(order: $order)['title']);

        $order['governorate'] = 'القاهرة';
        $this->assertSame('طلب جديد #' . $order->id, $service->getNewOrderNotificationData(order: $order)['title']);
    }

    public function test_notification_names_website_and_app_orders(): void
    {
        $service = app(StaffNotificationService::class);

        $this->assertStringStartsWith('الموقع • ', $service->getNewOrderNotificationData(order: $this->createOrder(source: OrderSource::Website))['description']);
        $this->assertStringStartsWith('تطبيق • ', $service->getNewOrderNotificationData(order: $this->createOrder(source: OrderSource::App))['description']);
        $this->assertStringStartsWith('أوردر يدوي • ', $service->getNewOrderNotificationData(order: $this->createOrder(source: OrderSource::Manual))['description']);
    }

    public function test_orders_customer_service_types_in_are_manual_orders(): void
    {
        $this->assertStringContainsString(
            "'order_source' => OrderSource::Manual,",
            file_get_contents(app_path('Services/DeliveryAppStaffOrderCreateService.php')),
        );

        foreach (['en', 'eg'] as $locale) {
            $messages = include base_path("resources/lang/{$locale}/new-messages.php");
            foreach (OrderSource::cases() as $source) {
                if ($source !== OrderSource::EasyOrders) {
                    $this->assertArrayHasKey($source->labelKey(), $messages);
                }
            }
        }
    }

    public function test_customer_orders_are_tagged_website_unless_they_come_from_the_app(): void
    {
        $this->app->instance('request', Request::create('/checkout-complete', 'POST'));
        $this->assertSame(OrderSource::Website, OrderManager::getCustomerOrderSource());

        $this->app->instance('request', Request::create('/api/v1/customer/order/place', 'GET'));
        $this->assertSame(OrderSource::App, OrderManager::getCustomerOrderSource());

        $this->app->instance('request', Request::create('/payment-success', 'GET', ['payment_request_from' => 'app']));
        $this->assertSame(OrderSource::App, OrderManager::getCustomerOrderSource(), 'Online payments from the app return through a web callback.');

        $this->app->instance('request', Request::create('/payment-success', 'GET', ['payment_request_from' => 'web']));
        $this->assertSame(OrderSource::Website, OrderManager::getCustomerOrderSource());
    }

    public function test_postponed_orders_due_today_are_pushed_to_every_active_admin_and_customer_service_account(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('order_status')->default('pending');
            $table->date('scheduled_for')->nullable();
        });
        $today = now(config('order_regions.timezone'))->format('Y-m-d');
        DB::table('orders')->insert([['order_status' => 'confirmed', 'scheduled_for' => $today], ['order_status' => 'pending', 'scheduled_for' => $today]]);
        $failingAdminId = $this->createAccount(role: DeliveryManAppRole::Admin);
        $customerServiceId = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $this->createAccount(role: DeliveryManAppRole::DeliveryMan);
        $this->createAccount(role: DeliveryManAppRole::CustomerService, isActive: false);

        $notifiedIds = [];
        $service = Mockery::mock(StaffNotificationService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('sendPushNotificationToDeliveryManDevices')
            ->andReturnUsing(function (DeliveryMan $deliveryMan, array $data) use (&$notifiedIds, $failingAdminId) {
                $notifiedIds[] = $deliveryMan->id;
                $this->assertSame(StaffNotificationService::POSTPONED_TODAY_TYPE, $data['type']);
                $this->assertStringStartsWith('2 ', $data['description']);
                if ($deliveryMan->id === $failingAdminId) {
                    throw new \RuntimeException('FCM down');
                }
            });

        $this->assertSame(2, $service->notifyPostponedOrdersDueToday());
        $this->assertEqualsCanonicalizing([$failingAdminId, $customerServiceId], $notifiedIds);
    }

    public function test_a_failing_push_never_breaks_the_order_flow(): void
    {
        $this->createAccount(role: DeliveryManAppRole::Admin);
        $order = $this->createOrder(source: OrderSource::App);
        $service = Mockery::mock(StaffNotificationService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('sendPushNotificationToDeliveryManDevices')->andThrow(new \RuntimeException('FCM down'));

        $service->notifyNewOrder(order: $order);

        $this->assertTrue(true);
    }

    private function createAccount(DeliveryManAppRole $role, bool $isActive = true): int
    {
        static $phone = 500000000;

        return DB::table('delivery_men')->insertGetId([
            'f_name' => 'Staff',
            'phone' => (string)++$phone,
            'is_active' => $isActive ? 1 : 0,
            'app_role' => $role->value,
        ]);
    }

    private function createOrder(OrderSource $source): Order
    {
        $orderId = DB::table('orders')->insertGetId([
            'shipping_cost' => 60,
            'order_source' => $source->value,
            'external_order_id' => $source === OrderSource::EasyOrders ? 'eo-' . uniqid() : null,
            'shipping_address_data' => json_encode(['contact_person_name' => 'Mona Adel']),
        ]);
        DB::table('order_details')->insert(['order_id' => $orderId, 'qty' => 2, 'price' => 375]);

        return Order::findOrFail($orderId);
    }
}
