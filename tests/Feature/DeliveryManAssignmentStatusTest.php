<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Enums\OrderSource;
use App\Events\OrderStatusEvent;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Services\OrderStatusUpdateService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Giving an order to a delivery man sends it out for delivery; an order out with nobody goes back to packing after an hour.
 */
class DeliveryManAssignmentStatusTest extends TestCase
{
    private const RETURN_COMMAND = 'orders:return-without-delivery-man-to-packing';

    private int $deliveryManId;

    private int $staffId;

    private string $staffToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        Event::fake([OrderStatusEvent::class]);
        Carbon::setTestNow(Carbon::parse('2026-12-27 12:00:00', 'Africa/Cairo'));
        $this->deliveryManId = $this->createAccount(role: DeliveryManAppRole::DeliveryMan);
        $this->staffId = $this->createAccount(role: DeliveryManAppRole::Admin);
        $this->staffToken = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $this->staffId, 'auth_token' => $this->staffToken]);
    }

    #[DataProvider('assignedOrders')]
    public function test_assigning_a_delivery_man_sends_only_the_orders_of_today_out(string $status, ?string $scheduledFor, string $expectedStatus): void
    {
        $orderId = $this->createOrder(['order_status' => $status, 'scheduled_for' => $scheduledFor, 'customer_id' => 9]);

        $this->assign(orderId: $orderId, deliveryManId: $this->deliveryManId);

        $order = Order::findOrFail($orderId);
        $this->assertSame([$expectedStatus, $this->deliveryManId], [$order->order_status, (int)$order->delivery_man_id]);
        Event::assertDispatched(OrderStatusEvent::class, fn (OrderStatusEvent $event) => $event->key === 'new_order_assigned_message');
        $isSentOut = $status !== $expectedStatus;
        $this->assertSame($isSentOut ? 1 : 0, OrderStatusHistory::where(['order_id' => $orderId, 'user_type' => 'delivery_man', 'user_id' => $this->staffId])->count());
        $customerPushes = Event::dispatched(OrderStatusEvent::class, fn (OrderStatusEvent $event) => $event->key === 'out_for_delivery' && $event->type === 'customer');
        $this->assertCount($isSentOut ? 1 : 0, $customerPushes);
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string}>
     */
    public static function assignedOrders(): array
    {
        return [
            'not confirmed yet' => ['pending', null, 'out_for_delivery'],
            'confirmed' => ['confirmed', null, 'out_for_delivery'],
            'packed' => ['processing', null, 'out_for_delivery'],
            'postponed to today' => ['processing', '2026-12-27', 'out_for_delivery'],
            'postponed to a later day' => ['processing', '2026-12-28', 'processing'],
            'already out' => ['out_for_delivery', null, 'out_for_delivery'],
            'delivered' => ['delivered', null, 'delivered'],
            'canceled' => ['canceled', null, 'canceled'],
        ];
    }

    public function test_a_store_order_goes_out_through_the_store_status_flow(): void
    {
        $orderId = $this->createOrder(['order_source' => OrderSource::App->value]);
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldReceive('updateStatus')
            ->once()->with($orderId, 'out_for_delivery', $this->staffId, 'delivery_man', true)
            ->andReturn(['status' => 1, 'message' => 'ok']));

        $this->assign(orderId: $orderId, deliveryManId: $this->deliveryManId);
    }

    public function test_an_order_out_goes_back_to_packing_an_hour_after_losing_its_delivery_man(): void
    {
        $orderId = $this->createOrder(['customer_id' => 9]);
        $this->assign(orderId: $orderId, deliveryManId: $this->deliveryManId);
        $this->travel(3)->hours();
        $this->assign(orderId: $orderId, deliveryManId: null);
        Event::fake([OrderStatusEvent::class]);

        $this->travel(59)->minutes();
        $this->artisan(self::RETURN_COMMAND)->assertSuccessful();
        $this->assertSame('out_for_delivery', Order::findOrFail($orderId)->order_status);

        $this->travel(1)->minutes();
        $this->artisan(self::RETURN_COMMAND)->assertSuccessful();
        $this->assertSame('processing', Order::findOrFail($orderId)->order_status);
        Event::assertNotDispatched(OrderStatusEvent::class);
    }

    public function test_orders_with_a_delivery_man_or_a_shipping_company_stay_out(): void
    {
        $orderIds = [
            $this->createOrder(['order_status' => 'out_for_delivery', 'delivery_man_id' => $this->deliveryManId]),
            $this->createOrder(['order_status' => 'out_for_delivery', 'delivery_type' => 'third_party_delivery']),
        ];

        $this->travel(5)->hours();
        $this->artisan(self::RETURN_COMMAND)->assertSuccessful();

        $this->assertSame(2, Order::whereIn('id', $orderIds)->where('order_status', 'out_for_delivery')->count());
    }

    private function assign(int $orderId, ?int $deliveryManId): void
    {
        $this->putJson('/api/v2/delivery-man/staff/assign-delivery-man', ['order_id' => $orderId, 'delivery_man_id' => $deliveryManId], ['Authorization' => 'Bearer ' . $this->staffToken])
            ->assertOk()->assertJsonPath('status', 1);
    }

    private function createAccount(DeliveryManAppRole $role): int
    {
        return DB::table('delivery_men')->insertGetId(['f_name' => 'Mahmoud', 'l_name' => 'Ali', 'app_role' => $role->value]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createOrder(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId($attributes + ['order_status' => 'processing', 'order_source' => OrderSource::EasyOrders->value, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function createTables(): void
    {
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->boolean('is_active')->default(1);
            $table->boolean('is_online')->default(1);
            $table->string('app_role')->default('delivery_man');
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status');
            $table->string('order_source')->nullable();
            $table->string('seller_is')->default('admin');
            $table->unsignedBigInteger('seller_id')->default(1);
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->dateTime('deliveryman_assigned_at')->nullable();
            $table->string('delivery_type')->nullable();
            $table->string('delivery_service_name')->nullable();
            $table->string('third_party_delivery_tracking_id')->nullable();
            $table->date('scheduled_for')->nullable();
            $table->unsignedInteger('manual_rank')->nullable();
            $table->boolean('is_pause')->default(0);
            $table->timestamps();
        });
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('delivery_status')->nullable();
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('user_id');
            $table->string('user_type');
            $table->string('status');
            $table->string('cause')->nullable();
            $table->timestamps();
        });
        Schema::create('sellers', fn (Blueprint $table) => $table->id());
        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->nullable();
        });
        Schema::create('storages', function (Blueprint $table) {
            $table->id();
            $table->string('data_type');
            $table->string('data_id', 100);
            $table->string('key')->nullable();
            $table->string('value')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_10_29_002728_create_delivery_man_devices_table.php'))->up();
        (require base_path('database/migrations/2026_11_28_065306_create_order_activity_logs_table.php'))->up();
    }
}
