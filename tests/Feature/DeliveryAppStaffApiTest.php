<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Enums\OrderSource;
use App\Events\OrderStatusEvent;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\LuckyWheelWonGift;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Repositories\DeliveryManRepository;
use App\Services\OrderPaymentProofService;
use App\Services\OrderStatusUpdateService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class DeliveryAppStaffApiTest extends TestCase
{
    private const STAFF_ENDPOINT = '/api/v2/delivery-man/staff/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        Event::fake([OrderStatusEvent::class]);
    }

    public function test_delivery_man_cannot_open_staff_endpoints(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan);

        $this->getJson(self::STAFF_ENDPOINT . 'orders', $this->authHeader($token))->assertForbidden();
    }

    public function test_customer_service_sees_every_order_with_its_source(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $deliveryManId = $this->createDeliveryMan(phone: '500000002');
        $this->createOrder(deliveryManId: $deliveryManId);
        $easyOrderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-1');

        $response = $this->getJson(self::STAFF_ENDPOINT . 'orders', $this->authHeader($token))->assertOk();

        $response->assertJsonPath('total_size', 2);
        $response->assertJsonPath('orders.0.id', $easyOrderId);
        $response->assertJsonPath('orders.0.order_source', OrderSource::EasyOrders->value);
        $response->assertJsonPath('orders.0.customer.name', 'Mona Adel');
        $response->assertJsonPath('orders.0.total_amount', 450);
        $response->assertJsonPath('orders.1.delivery_man.id', $deliveryManId);
        $response->assertJsonPath('orders.1.customer.latitude', 30.0561);
        $response->assertJsonPath('orders.1.customer.longitude', 31.3301);
        $response->assertJsonPath('orders.0.customer.longitude', null);
    }

    public function test_each_order_says_how_many_times_its_customer_has_bought(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $setCustomer = fn (int $orderId, string $phone, ?int $customerId = null) => DB::table('orders')->where('id', $orderId)->update([
            'shipping_address_data' => json_encode(['contact_person_name' => 'Mona Adel', 'phone' => $phone]),
            'customer_id' => $customerId,
            'is_guest' => $customerId === null ? 1 : 0,
        ]);
        $setCustomer($this->createOrder(status: 'delivered'), '01011111111');
        $setCustomer($this->createOrder(status: 'canceled'), '01011111111');
        $setCustomer($this->createOrder(status: 'pending'), '01011111111');
        $setCustomer($this->createOrder(status: 'delivered'), '01033333333', 9);
        $setCustomer($samePhone = $this->createOrder(status: 'pending'), '+201011111111');
        $setCustomer($sameAccount = $this->createOrder(status: 'confirmed'), '01044444444', 9);
        $setCustomer($newCustomer = $this->createOrder(status: 'confirmed'), '01022222222');

        $orders = collect($this->getJson(self::STAFF_ENDPOINT . 'orders', $this->authHeader($token))->assertOk()->json('orders'))->keyBy('id');

        $this->assertSame(2, $orders[$samePhone]['customer_orders_count']);
        $this->assertSame(2, $orders[$sameAccount]['customer_orders_count']);
        $this->assertSame(1, $orders[$newCustomer]['customer_orders_count']);
        $this->getJson(self::STAFF_ENDPOINT . "order-details?order_id={$samePhone}", $this->authHeader($token))->assertOk()->assertJsonPath('customer_orders_count', 2);
    }

    public function test_orders_can_be_filtered_by_status(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $this->createOrder(status: 'pending');
        $confirmedOrderId = $this->createOrder(status: 'confirmed');

        $this->getJson(self::STAFF_ENDPOINT . 'orders?status=confirmed', $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('total_size', 1)
            ->assertJsonPath('orders.0.id', $confirmedOrderId);
    }

    public function test_each_order_shows_when_its_status_last_changed(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $changedOrderId = $this->createOrder(status: 'confirmed');
        $untouchedOrderId = $this->createOrder(status: 'pending');
        foreach (['pending' => '2026-12-14 09:00:00', 'confirmed' => '2026-12-14 11:30:00'] as $status => $changedAt) {
            DB::table('order_status_histories')->insert(['order_id' => $changedOrderId, 'user_id' => 1, 'user_type' => 'admin', 'status' => $status, 'created_at' => $changedAt]);
        }

        $orders = collect($this->getJson(self::STAFF_ENDPOINT.'orders', $this->authHeader($token))->assertOk()->json('orders'))->keyBy('id');

        $this->assertStringStartsWith('2026-12-14T11:30:00', $orders[$changedOrderId]['status_changed_at']);
        $this->assertNull($orders[$untouchedOrderId]['status_changed_at']);
    }

    public function test_admin_sees_the_orders_of_one_delivery_man_filtered_by_date_with_status_counts(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $deliveryManId = $this->createDeliveryMan(phone: '500000002');
        $otherDeliveryManId = $this->createDeliveryMan(phone: '500000003');
        $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered', createdAt: '2026-10-10 12:00:00');
        $deliveredInRangeId = $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered', createdAt: '2026-11-02 23:30:00');
        $this->createOrder(deliveryManId: $deliveryManId, status: 'out_for_delivery', createdAt: '2026-11-03 09:00:00');
        $this->createOrder(deliveryManId: $otherDeliveryManId, status: 'delivered', createdAt: '2026-11-02 10:00:00');

        $response = $this->getJson(self::STAFF_ENDPOINT . "orders?delivery_man_id={$deliveryManId}&date_from=2026-11-01&date_to=2026-11-03&status=delivered", $this->authHeader($token))->assertOk();

        $response->assertJsonPath('total_size', 1);
        $response->assertJsonPath('orders.0.id', $deliveredInRangeId);
        $response->assertJsonPath('status_counts.delivered', 1);
        $response->assertJsonPath('status_counts.out_for_delivery', 1);
    }

    public function test_the_open_orders_of_a_delivery_man_are_listed_like_his_route_on_every_page(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $deliveryManId = $this->createDeliveryMan(phone: '500000002');
        DB::table('delivery_man_locations')->insert(['delivery_man_id' => $deliveryManId, 'latitude' => 30.00, 'longitude' => 31.2, 'recorded_at' => now()]);
        [$middleId, $urgentId, $nearPinnedId] = array_map(function (float $latitude) use ($deliveryManId): int {
            $orderId = $this->createOrder(deliveryManId: $deliveryManId, status: 'out_for_delivery');
            DB::table('orders')->where('id', $orderId)->update(['shipping_address_data->latitude' => $latitude, 'shipping_address_data->longitude' => 31.2]);

            return $orderId;
        }, [30.02, 30.09, 30.08]);
        $deliveredId = $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered');
        DB::table('orders')->where('id', $deliveredId)->update(['manual_rank' => 1]);
        DB::table('orders')->where('id', $urgentId)->update(['manual_rank' => 2, 'order_note' => 'Call before you come']);
        $getPage = fn (int $page): array => $this->getJson(self::STAFF_ENDPOINT . "orders?delivery_man_id={$deliveryManId}&limit=2&offset={$page}", $this->authHeader($token))->assertOk()->json('orders.*.id');

        $firstPage = $getPage(1);
        DB::table('orders')->where('id', $middleId)->update(['shipping_address_data->latitude' => 30.089]);

        $this->assertSame([$urgentId, $nearPinnedId, $middleId, $deliveredId], [...$firstPage, ...$getPage(2)]);
        $this->getJson(self::STAFF_ENDPOINT . "orders?delivery_man_id={$deliveryManId}", $this->authHeader($token))
            ->assertJsonPath('orders.0.order_note', 'Call before you come')
            ->assertJsonPath('orders.*.manual_rank', [2, null, null, null]);
    }

    public function test_date_filters_follow_the_last_update_not_the_creation_date(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $oldOrderUpdatedTodayId = $this->createOrder(createdAt: '2026-10-01 10:00:00');
        $this->createOrder(createdAt: '2026-10-02 10:00:00');
        DB::table('orders')->where('id', $oldOrderUpdatedTodayId)->update(['updated_at' => now()]);

        $response = $this->getJson(self::STAFF_ENDPOINT . 'orders?date_type=today', $this->authHeader($token))->assertOk();

        $response->assertJsonPath('total_size', 1);
        $response->assertJsonPath('orders.0.id', $oldOrderUpdatedTodayId);
    }

    public function test_date_range_must_end_after_it_starts(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);

        $this->getJson(self::STAFF_ENDPOINT . 'orders?date_from=2026-11-03&date_to=2026-11-01', $this->authHeader($token))->assertForbidden();
    }

    public function test_order_details_include_order_items(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-1');

        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $orderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('items.0.name', 'Grilled Sea Bass')
            ->assertJsonPath('items.0.qty', 2)
            ->assertJsonPath('is_editable', true)
            ->assertJsonPath('whatsapp_message', fn (string $message): bool => str_contains($message, 'Mona Adel') && str_contains($message, 'Grilled Sea Bass'));

        $appOrderId = $this->createOrder();
        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $appOrderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('is_editable', true)
            ->assertJsonPath('edit_type', 'catalog');

        $outForDeliveryOrderId = $this->createOrder(status: 'out_for_delivery');
        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $outForDeliveryOrderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('is_editable', true)
            ->assertJsonPath('edit_type', 'catalog');

        $offlinePaymentOrderId = $this->createOrder();
        DB::table('orders')->where('id', $offlinePaymentOrderId)->update(['payment_method' => 'offline_payment', 'payment_status' => 'unpaid']);
        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $offlinePaymentOrderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('is_editable', true);

        $deliveredOrderId = $this->createOrder(status: 'delivered');
        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $deliveredOrderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('is_editable', false)
            ->assertJsonPath('edit_type', null);

        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=999', $this->authHeader($token))->assertNotFound();
    }

    public function test_order_details_include_lucky_wheel_gifts_to_pack(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);

        $plainOrderId = $this->createOrder();
        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $plainOrderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('lucky_wheel_gifts', []);

        $giftOrderId = $this->createOrder();
        LuckyWheelWonGift::create([
            'customer_id' => 1,
            'spin_id' => 1,
            'name' => 'Free Tuna Can',
            'name_translations' => ['en' => 'Free Tuna Can', 'eg' => 'علبة تونة مجانية'],
            'order_id' => $giftOrderId,
            'awarded_at' => now(),
        ]);

        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $giftOrderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonCount(1, 'lucky_wheel_gifts')
            ->assertJsonPath('lucky_wheel_gifts.0.name', 'Free Tuna Can');
    }

    public function test_customer_service_edits_easy_orders_order_customer_items_and_note(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-1');
        $itemId = (int)DB::table('order_details')->where('order_id', $orderId)->value('id');

        $this->putJson(self::STAFF_ENDPOINT . 'update-easy-orders-order', [
            'order_id' => $orderId,
            'contact_person_name' => 'Mona Ali',
            'phone' => '01111111111',
            'address' => 'Heliopolis',
            'city' => 'Cairo',
            'order_note' => 'Call before delivery',
            'items' => [['id' => $itemId, 'qty' => 3, 'price' => 200]],
            'new_items' => [['name' => 'Shrimp Soup', 'qty' => 1, 'price' => 90]],
        ], $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('status', 1);

        $order = Order::with('details')->findOrFail($orderId);
        $this->assertSame('Mona Ali', $order->shipping_address_data->contact_person_name);
        $this->assertSame('Call before delivery', $order->order_note);
        $this->assertEquals(690, $order->order_amount);
        $this->assertCount(2, $order->details);
    }

    public function test_staff_saves_location_link_and_coordinates_and_details_return_them(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-location');
        $itemId = (int)DB::table('order_details')->where('order_id', $orderId)->value('id');
        $payload = [
            'order_id' => $orderId,
            'contact_person_name' => 'Mona Ali',
            'phone' => '01111111111',
            'items' => [['id' => $itemId, 'qty' => 1, 'price' => 100]],
        ];

        $this->putJson(self::STAFF_ENDPOINT . 'update-easy-orders-order', $payload + [
            'location_link' => 'https://maps.app.goo.gl/abc123',
            'latitude' => 30.1,
            'longitude' => 31.2,
        ], $this->authHeader($token))->assertOk();

        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $orderId, $this->authHeader($token))
            ->assertJsonPath('customer.location_link', 'https://maps.app.goo.gl/abc123')
            ->assertJsonPath('customer.latitude', 30.1)
            ->assertJsonPath('customer.longitude', 31.2);

        $this->putJson(self::STAFF_ENDPOINT . 'update-easy-orders-order', $payload + ['location_link' => null], $this->authHeader($token))->assertOk();

        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $orderId, $this->authHeader($token))
            ->assertJsonPath('customer.location_link', null)
            ->assertJsonPath('customer.latitude', 30.1);
    }

    public function test_staff_rejects_invalid_location_link_and_keeps_location_when_not_sent(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(status: 'confirmed');
        $payload = ['order_id' => $orderId, 'contact_person_name' => 'Mona Ali', 'phone' => '01111111111'];

        $this->putJson(self::STAFF_ENDPOINT . 'update-order', $payload + ['location_link' => 'not-a-url'], $this->authHeader($token))
            ->assertStatus(403);

        $this->putJson(self::STAFF_ENDPOINT . 'update-order', $payload, $this->authHeader($token))->assertOk();

        $this->assertSame(30.0561, (float)Order::findOrFail($orderId)->shipping_address_data->latitude);
    }

    public function test_staff_edits_shipping_cost_of_easy_orders_and_app_orders(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);

        $easyOrderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-shipping');
        $itemId = (int)DB::table('order_details')->where('order_id', $easyOrderId)->value('id');
        $this->putJson(self::STAFF_ENDPOINT . 'update-easy-orders-order', [
            'order_id' => $easyOrderId,
            'contact_person_name' => 'Mona Ali',
            'phone' => '01111111111',
            'items' => [['id' => $itemId, 'qty' => 2, 'price' => 200]],
            'shipping_cost' => 75,
        ], $this->authHeader($token))->assertOk();
        $this->assertEquals(75, Order::findOrFail($easyOrderId)->shipping_cost);

        $appOrderId = $this->createOrder(status: 'confirmed');
        $this->putJson(self::STAFF_ENDPOINT . 'update-order', [
            'order_id' => $appOrderId,
            'contact_person_name' => 'Mona Ali',
            'phone' => '01111111111',
            'shipping_cost' => 80,
        ], $this->authHeader($token))->assertOk();

        $appOrder = Order::findOrFail($appOrderId);
        $this->assertEquals(80, $appOrder->shipping_cost);
        $this->assertEquals(480, $appOrder->order_amount);

        $this->putJson(self::STAFF_ENDPOINT . 'update-order', [
            'order_id' => $appOrderId,
            'contact_person_name' => 'Mona Ali',
            'phone' => '01111111111',
        ], $this->authHeader($token))->assertOk();
        $this->assertEquals(80, Order::findOrFail($appOrderId)->shipping_cost);
    }

    public function test_order_details_show_the_coupon_and_friend_invitation_discounts_taken_off_the_total(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(status: 'confirmed');
        $getOrder = fn (): array => $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $orderId, $this->authHeader($token))->assertOk()->json();
        $fullTotal = $getOrder()['total_amount'];

        DB::table('orders')->where('id', $orderId)->update(['discount_amount' => 30, 'refer_and_earn_discount' => 50]);
        $order = $getOrder();

        $this->assertEquals(80, $order['discount_amount']);
        $this->assertEquals($fullTotal - 80, $order['total_amount']);
    }

    public function test_free_delivery_shows_as_free_and_stays_free_when_the_order_is_edited(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(status: 'confirmed');
        DB::table('orders')->where('id', $orderId)->update([
            'order_amount' => 400,
            'is_shipping_free' => 1,
            'extra_discount' => 50,
            'extra_discount_type' => 'free_shipping_over_order_amount',
        ]);
        $assertOrder = function (float $shownShippingCost, float $total) use ($orderId, $token): void {
            $order = $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $orderId, $this->authHeader($token))->assertOk()->json();
            $this->assertEquals([$shownShippingCost, $total, $total], [$order['shipping_cost'], $order['total_amount'], $order['order_amount']]);
        };
        $saveOrder = fn (float $shippingCost) => $this->putJson(self::STAFF_ENDPOINT . 'update-order', [
            'order_id' => $orderId,
            'contact_person_name' => 'Mona Ali',
            'phone' => '01111111111',
            'shipping_cost' => $shippingCost,
        ], $this->authHeader($token))->assertOk();

        $assertOrder(0, 400);
        $saveOrder(0);
        $assertOrder(0, 400);
        $this->assertEquals(50, Order::findOrFail($orderId)->shipping_cost);

        $saveOrder(30);
        $assertOrder(30, 430);
        $saveOrder(0);
        $assertOrder(0, 400);
    }

    public function test_create_order_is_limited_to_staff_and_needs_customer_and_products(): void
    {
        $deliveryManToken = $this->createAccount(role: DeliveryManAppRole::DeliveryMan);
        $this->postJson(self::STAFF_ENDPOINT . 'create-order', [], $this->authHeader($deliveryManToken))->assertForbidden();

        DB::table('delivery_man_devices')->delete();
        DB::table('delivery_men')->delete();
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);

        $this->postJson(self::STAFF_ENDPOINT . 'create-order', [
            'contact_person_name' => 'Mona Ali',
            'phone' => '01111111111',
            'products' => [],
        ], $this->authHeader($token))->assertStatus(403)->assertJsonStructure(['errors']);

        $this->postJson(self::STAFF_ENDPOINT . 'create-order', [
            'phone' => '01111111111',
            'products' => [['id' => 1, 'quantity' => 1]],
            'location_link' => 'not-a-url',
        ], $this->authHeader($token))->assertStatus(403)->assertJsonStructure(['errors']);

        $this->assertSame(0, Order::count());
    }

    public function test_delivery_man_sees_guest_order_address_and_phone_in_the_shipping_address_block(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        $orderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-9', deliveryManId: $deliveryManId);

        $currentOrders = $this->getJson('/api/v2/delivery-man/current-orders', $this->authHeader($token))->assertOk();
        $currentOrders->assertJsonPath('0.id', $orderId);
        $currentOrders->assertJsonPath('0.shipping_address.contact_person_name', 'Mona Adel');
        $currentOrders->assertJsonPath('0.shipping_address.phone', '01000000000');
        $currentOrders->assertJsonPath('0.shipping_address.latitude', '30.0561');

        $this->getJson('/api/v2/delivery-man/all-orders?search=01000000000', $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('0.shipping_address.address', 'Nasr City');

        $this->getJson('/api/v2/delivery-man/order-item?id=' . $orderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('shipping_address.city', 'Cairo');
    }

    public function test_delivery_man_search_never_returns_orders_of_other_delivery_men(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        $otherDeliveryManId = $this->createDeliveryMan(phone: '500000009');
        $this->createOrder(deliveryManId: $otherDeliveryManId);

        $this->getJson('/api/v2/delivery-man/all-orders?search=01000000000', $this->authHeader($token))
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_current_orders_put_undated_orders_after_dated_ones(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        $undatedOrderId = $this->createOrder(deliveryManId: $deliveryManId);
        $datedOrderId = $this->createOrder(deliveryManId: $deliveryManId);
        DB::table('orders')->where('id', $datedOrderId)->update(['expected_delivery_date' => now()->addDay()]);

        $this->getJson('/api/v2/delivery-man/current-orders', $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('0.id', $datedOrderId)
            ->assertJsonPath('1.id', $undatedOrderId);
    }

    public function test_delivery_man_order_details_return_easy_orders_item_with_text_product_id(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        $orderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-7', deliveryManId: $deliveryManId);
        DB::table('order_details')->where('order_id', $orderId)->update([
            'product_details' => json_encode(['source' => 'easy_orders', 'id' => 'a1b2-c3d4', 'name' => 'Grilled Sea Bass']),
        ]);

        $this->getJson('/api/v2/delivery-man/order-details?order_id=' . $orderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('0.product_details.name', 'Grilled Sea Bass')
            ->assertJsonPath('0.product_details.id', null);
    }

    public function test_delivery_man_total_includes_shipping_for_easy_orders_only(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        $easyOrderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-5', deliveryManId: $deliveryManId);
        $appOrderId = $this->createOrder(deliveryManId: $deliveryManId);

        $response = $this->getJson('/api/v2/delivery-man/all-orders', $this->authHeader($token))->assertOk();

        $this->assertEquals(500, collect($response->json())->firstWhere('id', $easyOrderId)['order_amount']);
        $this->assertEquals(450, collect($response->json())->firstWhere('id', $appOrderId)['order_amount']);
        $this->assertDatabaseHas('orders', ['id' => $easyOrderId, 'order_amount' => 450]);
    }

    public function test_all_orders_without_paging_params_returns_the_full_flat_list(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        foreach (['2026-12-01 10:00:00', '2026-12-02 10:00:00', '2026-12-03 10:00:00'] as $createdAt) {
            $this->createOrder(deliveryManId: $deliveryManId, createdAt: $createdAt);
        }

        // Old app builds send no paging params: they must keep getting every order as a flat array, unwrapped.
        $this->getJson('/api/v2/delivery-man/all-orders', $this->authHeader($token))
            ->assertOk()
            ->assertJsonCount(3)
            ->assertJsonMissingPath('total_size')
            ->assertJsonMissingPath('orders');
    }

    public function test_all_orders_pages_when_paging_params_are_sent(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        $oldestId = $this->createOrder(deliveryManId: $deliveryManId, createdAt: '2026-12-01 10:00:00');
        $middleId = $this->createOrder(deliveryManId: $deliveryManId, createdAt: '2026-12-02 10:00:00');
        $newestId = $this->createOrder(deliveryManId: $deliveryManId, createdAt: '2026-12-03 10:00:00');

        // latest() keeps the newest first; first page of two.
        $this->getJson('/api/v2/delivery-man/all-orders?limit=2&offset=1', $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('total_size', 3)
            ->assertJsonPath('limit', 2)
            ->assertJsonPath('offset', 1)
            ->assertJsonCount(2, 'orders')
            ->assertJsonPath('orders.0.id', $newestId)
            ->assertJsonPath('orders.1.id', $middleId);

        // Second page returns the remaining order only.
        $this->getJson('/api/v2/delivery-man/all-orders?limit=2&offset=2', $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('total_size', 3)
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.id', $oldestId);
    }

    public function test_all_orders_paging_keeps_the_status_filter(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        $this->createOrder(deliveryManId: $deliveryManId, status: 'pending', createdAt: '2026-12-01 10:00:00');
        $deliveredId = $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered', createdAt: '2026-12-02 10:00:00');

        $this->getJson('/api/v2/delivery-man/all-orders?status=delivered&limit=10&offset=1', $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('total_size', 1)
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.id', $deliveredId);
    }

    public function test_delivery_man_reads_the_admin_view_of_his_own_orders_only(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        $ownOrderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-3', deliveryManId: $deliveryManId);
        $otherOrderId = $this->createOrder(deliveryManId: $this->createDeliveryMan(phone: '500000008'));

        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $ownOrderId, $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('customer.name', 'Mona Adel')
            ->assertJsonPath('total_amount', 450);
        $this->getJson(self::STAFF_ENDPOINT . 'order-details?order_id=' . $otherOrderId, $this->authHeader($token))->assertNotFound();
    }

    public function test_easy_orders_editor_rejects_app_orders(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $orderId = $this->createOrder();

        $this->putJson(self::STAFF_ENDPOINT . 'update-easy-orders-order', [
            'order_id' => $orderId,
            'contact_person_name' => 'Mona Ali',
            'phone' => '01111111111',
        ], $this->authHeader($token))->assertForbidden();

        $this->assertSame(450.0, (float)Order::findOrFail($orderId)->order_amount);
    }

    public function test_editing_the_address_in_the_app_moves_the_order_to_the_governorate_it_names(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orders = [
            'update-order' => $this->createOrder(),
            'update-easy-orders-order' => $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-1'),
        ];

        foreach ($orders as $endpoint => $orderId) {
            DB::table('orders')->where('id', $orderId)->update(['governorate' => 'القاهرة', 'area' => 'مدينة نصر']);
            $edit = fn (string $address, ?string $city) => $this->putJson(self::STAFF_ENDPOINT . $endpoint, [
                'order_id' => $orderId,
                'contact_person_name' => 'Mona Ali',
                'phone' => '01111111111',
                'address' => $address,
                'city' => $city,
            ], $this->authHeader($token))->assertOk()->assertJsonPath('status', 1);

            $edit('Nasr City', 'Cairo');
            $this->assertSame(['القاهرة', 'مدينة نصر'], [Order::find($orderId)->governorate, Order::find($orderId)->area], $endpoint);

            $edit('طنطا، شارع البحر', 'Cairo');
            $this->assertSame(['الغربية', null], [Order::find($orderId)->governorate, Order::find($orderId)->area], $endpoint);

            $edit('مدينة نصر، شارع مكرم عبيد', 'القاهرة');
            $this->assertNull(Order::find($orderId)->governorate, $endpoint);
        }
    }

    public function test_customer_service_updates_app_order_customer_data_and_note_without_touching_items(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(status: 'confirmed');

        $this->putJson(self::STAFF_ENDPOINT . 'update-order', [
            'order_id' => $orderId,
            'contact_person_name' => 'Mona Ali',
            'phone' => '01111111111',
            'address' => 'Heliopolis',
            'city' => 'Cairo',
            'order_note' => 'Ring twice',
        ], $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('status', 1);

        $order = Order::with('details')->findOrFail($orderId);
        $this->assertSame('Mona Ali', $order->shipping_address_data->contact_person_name);
        $this->assertSame('Heliopolis', $order->shipping_address_data->address);
        $this->assertSame(30.0561, (float)$order->shipping_address_data->latitude);
        $this->assertSame('Ring twice', $order->order_note);
        $this->assertSame(2, (int)$order->details->sole()->qty);
        $this->assertSame(450.0, (float)$order->order_amount);
    }

    public function test_app_order_editor_rejects_easy_orders_and_finished_orders(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $easyOrderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-1');
        $deliveredOrderId = $this->createOrder(status: 'delivered');
        $payload = ['contact_person_name' => 'Mona Ali', 'phone' => '01111111111'];

        $this->putJson(self::STAFF_ENDPOINT . 'update-order', ['order_id' => $easyOrderId] + $payload, $this->authHeader($token))->assertForbidden();
        $this->putJson(self::STAFF_ENDPOINT . 'update-order', ['order_id' => $deliveredOrderId] + $payload, $this->authHeader($token))->assertForbidden();
        $this->postJson(self::STAFF_ENDPOINT . 'edit-order-preview', ['order_id' => $deliveredOrderId, 'products' => [['id' => 1, 'quantity' => 1]]], $this->authHeader($token))->assertForbidden();

        $this->assertSame('Mona Adel', Order::findOrFail($deliveredOrderId)->shipping_address_data->contact_person_name);
    }

    public function test_customer_service_status_change_on_easy_orders_order_uses_the_easy_orders_lifecycle(): void
    {
        $staffId = null;
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService, accountId: $staffId);
        $orderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-1');
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('updateStatus'));

        $this->putJson(self::STAFF_ENDPOINT . 'update-order-status', ['order_id' => $orderId, 'status' => 'confirmed'], $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('status', 1);

        $this->assertSame('confirmed', Order::findOrFail($orderId)->order_status);
        $history = OrderStatusHistory::sole();
        $this->assertSame(['delivery_man', $staffId], [$history->user_type, (int)$history->user_id]);
    }

    public function test_customer_service_status_change_on_app_order_uses_the_admin_status_flow(): void
    {
        $staffId = null;
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService, accountId: $staffId);
        $orderId = $this->createOrder();
        $this->mock(OrderStatusUpdateService::class, function (MockInterface $mock) use ($orderId, $staffId) {
            $mock->shouldReceive('updateStatus')
                ->once()
                ->with($orderId, 'delivered', $staffId, 'delivery_man', true)
                ->andReturn(['status' => 1, 'message' => 'ok']);
        });

        $this->putJson(self::STAFF_ENDPOINT . 'update-order-status', ['order_id' => $orderId, 'status' => 'delivered'], $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('status', 1);
    }

    public function test_status_change_rejects_unknown_status(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder();

        $this->putJson(self::STAFF_ENDPOINT . 'update-order-status', ['order_id' => $orderId, 'status' => 'lost'], $this->authHeader($token))
            ->assertForbidden();
    }

    public function test_customer_service_cannot_use_admin_only_endpoints(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);

        $this->getJson(self::STAFF_ENDPOINT . 'dashboard-stats', $this->authHeader($token))->assertForbidden();
    }

    public function test_customer_service_sees_the_delivery_men_and_assigns_them(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $deliveryManId = $this->createDeliveryMan(phone: '500000009');
        $orderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-1');

        $this->getJson(self::STAFF_ENDPOINT . 'delivery-men', $this->authHeader($token))->assertOk();
        $this->putJson(self::STAFF_ENDPOINT . 'assign-delivery-man', ['order_id' => $orderId, 'delivery_man_id' => $deliveryManId], $this->authHeader($token))
            ->assertOk();
        $this->assertSame($deliveryManId, (int)Order::findOrFail($orderId)->delivery_man_id);
    }

    public function test_admin_assigns_only_active_delivery_men(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $deliveryManId = $this->createDeliveryMan(phone: '500000002');
        $customerServiceId = $this->createDeliveryMan(phone: '500000003', role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-1');

        $this->putJson(self::STAFF_ENDPOINT . 'assign-delivery-man', ['order_id' => $orderId, 'delivery_man_id' => $customerServiceId], $this->authHeader($token))
            ->assertNotFound();
        $this->assertNull(Order::findOrFail($orderId)->delivery_man_id);

        $this->putJson(self::STAFF_ENDPOINT . 'assign-delivery-man', ['order_id' => $orderId, 'delivery_man_id' => $deliveryManId], $this->authHeader($token))
            ->assertOk();
        $this->assertSame($deliveryManId, (int)Order::findOrFail($orderId)->delivery_man_id);
        Event::assertDispatched(OrderStatusEvent::class, fn (OrderStatusEvent $event): bool => $event->key === 'new_order_assigned_message');
    }

    public function test_admin_removes_the_delivery_man_from_an_order_unless_it_is_delivered(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $deliveryManId = $this->createDeliveryMan(phone: '500000004');
        $orderId = $this->createOrder(deliveryManId: $deliveryManId, status: 'out_for_delivery');
        $deliveredOrderId = $this->createOrder(deliveryManId: $deliveryManId, status: 'delivered');

        $this->putJson(self::STAFF_ENDPOINT . 'assign-delivery-man', ['order_id' => $orderId, 'delivery_man_id' => null], $this->authHeader($token))->assertOk();
        $this->putJson(self::STAFF_ENDPOINT . 'assign-delivery-man', ['order_id' => $deliveredOrderId, 'delivery_man_id' => null], $this->authHeader($token))->assertForbidden();
        $this->putJson(self::STAFF_ENDPOINT . 'assign-delivery-man', ['order_id' => $orderId], $this->authHeader($token))->assertForbidden();

        $this->assertNull(Order::findOrFail($orderId)->delivery_man_id);
        $this->assertSame($deliveryManId, (int)Order::findOrFail($deliveredOrderId)->delivery_man_id);
    }

    public function test_admin_updates_payment_status(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $orderId = $this->createOrder();

        $this->putJson(self::STAFF_ENDPOINT . 'update-payment-status', ['order_id' => $orderId, 'payment_status' => 'paid'], $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('status', 1);

        $this->assertSame('paid', Order::findOrFail($orderId)->payment_status);
    }

    public function test_customer_service_marks_order_paid_only_with_transfer_screenshot(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder();
        $this->mock(OrderPaymentProofService::class, function (MockInterface $mock) use ($orderId) {
            $mock->shouldReceive('store')->once()->withArgs(fn (int $proofOrderId): bool => $proofOrderId === $orderId);
        });

        $this->putJson(self::STAFF_ENDPOINT . 'update-payment-status', ['order_id' => $orderId, 'payment_status' => 'paid'], $this->authHeader($token))
            ->assertForbidden();
        $this->assertSame('unpaid', Order::findOrFail($orderId)->payment_status);

        $this->withHeaders($this->authHeader($token))
            ->put(self::STAFF_ENDPOINT . 'update-payment-status', [
                'order_id' => $orderId,
                'payment_status' => 'paid',
                'payment_proof' => UploadedFile::fake()->createWithContent(
                    'transfer.png',
                    base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='),
                ),
            ])
            ->assertOk()
            ->assertJsonPath('status', 1);
        $this->assertSame('paid', Order::findOrFail($orderId)->payment_status);
    }

    public function test_admin_sees_delivery_men_and_today_stats_without_staff_accounts(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $deliveryManId = $this->createDeliveryMan(phone: '500000002', isOnline: true);
        $this->createOrder(deliveryManId: $deliveryManId, status: 'out_for_delivery');
        $this->createOrder(status: 'delivered');
        $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-1');

        $this->getJson(self::STAFF_ENDPOINT . 'delivery-men', $this->authHeader($token))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $deliveryManId)
            ->assertJsonPath('0.open_orders_count', 1);

        $this->getJson(self::STAFF_ENDPOINT . 'dashboard-stats', $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('total_orders', 3)
            ->assertJsonPath('status_counts.delivered', 1)
            ->assertJsonPath('easy_orders_count', 1)
            ->assertJsonPath('open_orders', 2)
            ->assertJsonPath('unassigned_open_orders', 1)
            ->assertJsonPath('online_delivery_men', 1);
    }

    public function test_dashboard_sales_count_only_orders_delivered_today(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $this->createOrder();
        $oldOrderDeliveredTodayId = $this->createOrder(status: 'delivered', createdAt: '2026-10-01 10:00:00');
        DB::table('orders')->where('id', $oldOrderDeliveredTodayId)->update(['updated_at' => now()]);
        $this->createOrder(status: 'delivered', createdAt: '2026-10-02 10:00:00');

        $this->getJson(self::STAFF_ENDPOINT . 'dashboard-stats', $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('total_amount', 450)
            ->assertJsonPath('delivered_amount', 450)
            ->assertJsonPath('delivered_orders_count', 1);
    }

    public function test_dashboard_stats_follow_the_selected_day_and_count_shipping_of_easy_orders(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $appOrderId = $this->createOrder(status: 'delivered', createdAt: '2026-10-01 10:00:00');
        $easyOrderId = $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-8', status: 'delivered', createdAt: '2026-10-01 10:00:00');
        $otherDayOrderId = $this->createOrder(status: 'delivered', createdAt: '2026-10-01 10:00:00');
        foreach ([[$appOrderId, '2026-11-02 10:00:00'], [$easyOrderId, '2026-11-02 12:00:00'], [$otherDayOrderId, '2026-11-05 12:00:00']] as [$orderId, $deliveredAt]) {
            DB::table('order_status_histories')->insert(['order_id' => $orderId, 'user_id' => 1, 'user_type' => 'admin', 'status' => 'delivered', 'created_at' => $deliveredAt, 'updated_at' => $deliveredAt]);
        }

        $this->getJson(self::STAFF_ENDPOINT . 'dashboard-stats?date_from=2026-11-02&date_to=2026-11-02', $this->authHeader($token))
            ->assertOk()
            ->assertJsonPath('delivered_amount', 950)
            ->assertJsonPath('total_amount', 950)
            ->assertJsonPath('delivered_orders_count', 2);
        $this->getJson(self::STAFF_ENDPOINT . 'dashboard-stats?date_from=2026-11-03&date_to=2026-11-02', $this->authHeader($token))->assertForbidden();
    }

    public function test_dashboard_stats_show_the_cash_of_each_delivery_man_for_the_day(): void
    {
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);
        $firstId = $this->createDeliveryMan(phone: '500000002');
        $secondId = $this->createDeliveryMan(phone: '500000003');
        $this->createOrder(deliveryManId: $firstId, status: 'delivered');
        $paidOrderId = $this->createOrder(deliveryManId: $firstId, status: 'delivered');
        DB::table('orders')->where('id', $paidOrderId)->update(['payment_status' => 'paid']);
        $this->createOrder(source: OrderSource::EasyOrders, externalOrderId: 'eo-9', deliveryManId: $secondId, status: 'delivered');
        $this->createOrder(deliveryManId: $secondId, status: 'out_for_delivery');
        $this->createOrder(deliveryManId: $secondId, status: 'delivered', createdAt: '2026-10-02 10:00:00');
        $this->createOrder(status: 'delivered');

        $response = $this->getJson(self::STAFF_ENDPOINT . 'dashboard-stats', $this->authHeader($token))
            ->assertOk()
            ->assertJsonCount(3, 'delivery_men_cash');
        $rows = collect($response->json('delivery_men_cash'));

        $this->assertSame($secondId, $rows[0]['id']);
        $this->assertSame('Omar Hassan', $rows[0]['name']);
        $this->assertEquals([500, 1, 0, 0], [$rows[0]['cash_amount'], $rows[0]['cash_orders_count'], $rows[0]['online_amount'], $rows[0]['online_orders_count']]);
        $first = $rows->firstWhere('id', $firstId);
        $this->assertEquals([450, 1, 450, 1], [$first['cash_amount'], $first['cash_orders_count'], $first['online_amount'], $first['online_orders_count']]);
        $this->assertEquals(450, $rows->firstWhere('id', null)['cash_amount']);
        $this->assertEquals($response->json('offline_amount'), $rows->sum('cash_amount'));
        $this->assertEquals($response->json('online_paid_amount'), $rows->sum('online_amount'));
    }

    public function test_auto_assignment_never_picks_a_staff_account(): void
    {
        $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $deliveryManId = $this->createDeliveryMan(phone: '500000002');
        $this->createOrder(deliveryManId: $deliveryManId);

        $this->assertSame($deliveryManId, app(DeliveryManRepository::class)->getActiveWithFewestOpenOrders(sellerId: 0)->id);
    }

    /**
     * @return array<string, string>
     */
    private function authHeader(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    private function createAccount(DeliveryManAppRole $role, ?int &$accountId = null): string
    {
        $accountId = $this->createDeliveryMan(phone: '500000001', role: $role);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return $token;
    }

    private function createDeliveryMan(string $phone, DeliveryManAppRole $role = DeliveryManAppRole::DeliveryMan, bool $isOnline = false): int
    {
        return DB::table('delivery_men')->insertGetId([
            'f_name' => 'Omar',
            'l_name' => 'Hassan',
            'country_code' => '+20',
            'phone' => $phone,
            'is_active' => 1,
            'is_online' => $isOnline ? 1 : 0,
            'app_role' => $role->value,
        ]);
    }

    private function createOrder(OrderSource $source = OrderSource::App, ?string $externalOrderId = null, ?int $deliveryManId = null, string $status = 'pending', ?string $createdAt = null): int
    {
        $orderId = DB::table('orders')->insertGetId([
            'is_guest' => 1,
            'order_status' => $status,
            'payment_status' => 'unpaid',
            'payment_method' => 'cash_on_delivery',
            'order_amount' => 450,
            'shipping_cost' => 50,
            'delivery_man_id' => $deliveryManId,
            'seller_id' => 1,
            'seller_is' => 'admin',
            'order_type' => 'default_type',
            'order_source' => $source->value,
            'external_order_id' => $externalOrderId,
            'shipping_address_data' => json_encode(['contact_person_name' => 'Mona Adel', 'phone' => '01000000000', 'address' => 'Nasr City', 'city' => 'Cairo', 'latitude' => '30.0561', 'longitude' => $source === OrderSource::App ? '31.3301' : null]),
            'created_at' => $createdAt ?? now(),
            'updated_at' => $createdAt ?? now(),
        ]);
        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_id' => null,
            'seller_id' => 1,
            'product_details' => json_encode(['name' => 'Grilled Sea Bass', 'sku' => 'SB-1']),
            'qty' => 2,
            'price' => 200,
            'delivery_status' => $status,
            'payment_status' => 'unpaid',
            'is_stock_decreased' => 0,
        ]);

        return $orderId;
    }

    private function createTables(): void
    {
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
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
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->string('phone')->nullable();
            $table->timestamps();
        });
        Schema::create('sellers', function (Blueprint $table) {
            $table->id();
            $table->string('image')->nullable();
            $table->timestamps();
        });
        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id');
            $table->timestamps();
        });
        Schema::create('shipping_addresses', function (Blueprint $table) {
            $table->id();
            $table->string('contact_person_name')->nullable();
            $table->string('phone')->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->string('country_code')->nullable();
            $table->string('phone')->nullable();
            $table->string('image')->nullable();
            $table->string('password')->nullable();
            $table->boolean('is_active')->default(1);
            $table->boolean('is_online')->default(0);
            $table->string('auth_token')->nullable();
            $table->string('fcm_token')->nullable();
            $table->string('app_language')->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('customer_id')->nullable();
            $table->boolean('is_guest')->default(0);
            $table->boolean('is_pause')->default(0);
            $table->string('order_status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->string('payment_method')->nullable();
            $table->decimal('order_amount', 40, 20)->default(0);
            $table->decimal('shipping_cost', 40, 20)->default(0);
            $table->boolean('is_shipping_free')->default(false);
            $table->decimal('extra_discount', 40, 20)->default(0);
            $table->string('extra_discount_type')->nullable();
            $table->decimal('discount_amount', 40, 20)->default(0);
            $table->decimal('refer_and_earn_discount', 40, 20)->default(0);
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->string('governorate', 100)->nullable();
            $table->string('area', 100)->nullable();
            $table->date('scheduled_for')->nullable();
            $table->string('delivery_period', 50)->nullable();
            $table->unsignedInteger('manual_rank')->nullable();
            $table->string('delivery_type')->nullable();
            $table->string('delivery_service_name')->nullable();
            $table->string('third_party_delivery_tracking_id')->nullable();
            $table->timestamp('deliveryman_assigned_at')->nullable();
            $table->timestamp('expected_delivery_date')->nullable();
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->string('seller_is')->nullable();
            $table->unsignedBigInteger('shipping_address')->nullable();
            $table->text('shipping_address_data')->nullable();
            $table->text('order_note')->nullable();
            $table->string('order_type')->default('default_type');
            $table->timestamps();
        });
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->longText('product_details')->nullable();
            $table->integer('qty')->default(0);
            $table->decimal('price', 40, 20)->default(0);
            $table->decimal('discount', 40, 20)->default(0);
            $table->decimal('tax', 40, 20)->default(0);
            $table->string('tax_model')->nullable();
            $table->text('variation')->nullable();
            $table->string('delivery_status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->string('variant')->nullable();
            $table->boolean('is_stock_decreased')->default(1);
            $table->timestamps();
        });
        Schema::create('order_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->decimal('delivery_charge', 40, 20)->default(0);
            $table->timestamps();
        });
        Schema::create('lucky_wheel_won_gifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('spin_id');
            $table->unsignedBigInteger('reward_id')->nullable();
            $table->string('name');
            $table->text('name_translations')->nullable();
            $table->string('image')->nullable();
            $table->string('image_storage_type')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->timestamp('awarded_at')->nullable();
            $table->timestamps();
        });
        Schema::create('colors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->timestamps();
        });
        Schema::create('order_edit_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->decimal('order_due_amount', 40, 2)->default(0);
            $table->decimal('order_return_amount', 40, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('order_id');
            $table->bigInteger('user_id');
            $table->string('user_type');
            $table->string('status');
            $table->string('cause')->nullable();
            $table->timestamps();
        });

        foreach ([
            '2026_10_29_002728_create_delivery_man_devices_table.php',
            '2026_11_07_180000_add_order_source_to_orders_table.php',
            '2026_11_08_100000_add_app_role_to_delivery_men_table.php',
            '2026_11_28_065306_create_order_activity_logs_table.php',
            '2026_12_24_100000_create_order_exchanges_tables.php',
            '2026_12_16_002853_create_delivery_man_locations_table.php',
            '2027_01_02_120000_create_map_link_locations_table.php',
        ] as $migration) {
            (require base_path('database/migrations/' . $migration))->up();
        }
    }
}
