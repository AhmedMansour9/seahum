<?php

namespace Tests\Feature\Warehouse;

use App\Enums\DeliveryManAppRole;
use App\Enums\Warehouse\WarehouseDispatchStatus;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderExchange;
use App\Models\WarehouseOrderDispatch;
use App\Services\OrderExchangeService;
use App\Services\WarehouseEasyOrdersLinkService;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseProductComponentService;
use App\Services\WarehouseProfitReportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A customer gives back items of a delivered order for other products: a new order asks for the difference only,
 * and the items given back reach the warehouse once staff confirm them.
 */
class OrderExchangeTest extends TestCase
{
    use InteractsWithWarehouse;

    private const EXCHANGE_URL = '/api/v2/delivery-man/staff/exchange-order';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
        $this->addOrderCreationColumns();
        if (!Schema::hasColumn('delivery_men', 'app_role')) {
            Schema::table('delivery_men', fn (Blueprint $table) => $table->string('app_role')->default('delivery_man'));
        }
        (require base_path('database/migrations/2026_10_29_002728_create_delivery_man_devices_table.php'))->up();
        DB::table('business_settings')->insert(['type' => 'currency_model', 'value' => 'single_currency']);
    }

    public function test_exchange_creates_an_order_for_the_difference_and_moves_both_goods(): void
    {
        [$salmon, $shrimp] = [$this->createStoreProduct('Salmon', 300), $this->createStoreProduct('Shrimp', 500)];
        $this->setStock(productId: $salmon, quantity: 10);
        $this->setStock(productId: $shrimp, quantity: 10);
        $order = $this->createDeliveredOrder(lines: [[$salmon, 3, 300]]);

        $response = $this->exchange(order: $order, returned: [$this->lineOf($order) => 2], products: [['id' => $shrimp, 'quantity' => 2, 'price' => 500]], credit: 600, shippingCost: 50);

        $exchange = OrderExchange::sole();
        $exchangeOrder = Order::findOrFail($exchange->exchange_order_id);
        $response->assertOk()->assertJsonPath('order_id', $exchangeOrder->id);
        $this->assertSame('confirmed', $exchangeOrder->order_status);
        $this->assertSame(450.0, $exchangeOrder->order_amount);
        $this->assertSame('01000000000', $exchangeOrder->shipping_address_data->phone);
        $this->assertStringContainsString('#' . $order->id, $exchangeOrder->order_note);
        $this->assertSame('delivered', $order->fresh()->order_status);
        $this->assertSame([7.0, 10.0], [$this->stockOf($salmon), $this->stockOf($shrimp)], 'Nothing moves before the goods do.');
        $this->assertSame(1, app(WarehouseOrderService::class)->countPendingReturns());

        $this->changeOrderStatus(order: $exchangeOrder, status: 'out_for_delivery');
        $this->actingAsAdmin()->post(route('admin.warehouse.exchange-returns.confirm', ['id' => $exchange->id]))->assertRedirect(route('admin.warehouse.returns'));
        $this->actingAsAdmin()->post(route('admin.warehouse.exchange-returns.confirm', ['id' => $exchange->id]));

        $this->assertSame([9.0, 8.0], [$this->stockOf($salmon), $this->stockOf($shrimp)], 'Confirming twice puts the goods back only once.');
        $this->assertSame(0, app(WarehouseOrderService::class)->countPendingReturns());
    }

    public function test_credit_left_pays_for_the_delivery_then_goes_back_to_the_customer(): void
    {
        $this->assertSame(['discount' => 600.0, 'shipping_cost' => 50.0, 'refund' => 0.0], OrderExchangeService::getAmounts(goodsAmount: 1000, credit: 600, shippingCost: 50));
        $this->assertSame(['discount' => 200.0, 'shipping_cost' => 0.0, 'refund' => 50.0], OrderExchangeService::getAmounts(goodsAmount: 200, credit: 300, shippingCost: 50));
        $this->assertSame(['discount' => 200.0, 'shipping_cost' => 20.0, 'refund' => 0.0], OrderExchangeService::getAmounts(goodsAmount: 200, credit: 230, shippingCost: 50));
    }

    public function test_refund_is_taken_off_the_sales_of_the_profit_report(): void
    {
        [$salmon, $sauce] = [$this->createStoreProduct('Salmon', 300), $this->createStoreProduct('Sauce', 100)];
        $order = $this->createDeliveredOrder(lines: [[$salmon, 1, 300]]);
        $this->exchange(order: $order, returned: [$this->lineOf($order) => 1], products: [['id' => $sauce, 'quantity' => 1, 'price' => 100]], credit: 300);
        $this->changeOrderStatus(order: Order::findOrFail(OrderExchange::sole()->exchange_order_id), status: 'delivered');

        $report = app(WarehouseProfitReportService::class)->getReport(fromDate: now(), toDate: now());

        $this->assertSame(200.0, OrderExchange::sole()->refund_amount);
        $this->assertSame(100.0, $report['summary']['sales']);
    }

    public function test_offers_and_easy_orders_items_come_back_as_what_they_took_out(): void
    {
        [$offer, $trimming, $sauce] = [$this->createStoreProduct('Offer', 500), $this->createStoreProduct('Trimming', 100), $this->createStoreProduct('Sauce', 50)];
        app(WarehouseProductComponentService::class)->saveComponents(productId: $offer, components: [$trimming => 5]);
        app(WarehouseEasyOrdersLinkService::class)->link(itemName: 'Trimming offer', itemVariant: null, productId: $offer, quantity: 1);
        $this->setStock(productId: $trimming, quantity: 20);
        $order = $this->createOrder(lines: []);
        $this->addEasyOrdersLine(order: $order, itemName: 'Trimming offer', quantity: 2);
        $this->makeDelivered($order);
        $this->assertSame(10.0, $this->stockOf($trimming));

        $this->exchange(order: $order, returned: [$this->lineOf($order) => 1], products: [['id' => $sauce, 'quantity' => 1, 'price' => 50]], credit: 0);
        app(OrderExchangeService::class)->confirmReturn(exchangeId: OrderExchange::sole()->id, adminId: null);

        $this->assertSame(15.0, $this->stockOf($trimming));
    }

    public function test_goods_given_back_are_not_taken_out_again_when_the_old_order_is_synced(): void
    {
        [$salmon, $sauce] = [$this->createStoreProduct('Salmon', 300), $this->createStoreProduct('Sauce', 50)];
        $this->setStock(productId: $salmon, quantity: 10);
        $order = $this->createDeliveredOrder(lines: [[$salmon, 3, 300]]);
        $this->exchange(order: $order, returned: [$this->lineOf($order) => 1], products: [['id' => $sauce, 'quantity' => 1, 'price' => 50]], credit: 50);
        app(OrderExchangeService::class)->confirmReturn(exchangeId: OrderExchange::sole()->id, adminId: null);

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        $this->changeOrderStatus(order: $order, status: 'delivered');
        $this->assertSame(8.0, $this->stockOf($salmon));

        $this->changeOrderStatus(order: $order, status: 'returned');
        app(WarehouseOrderService::class)->confirmReturn(dispatch: WarehouseOrderDispatch::where('order_id', $order->id)->sole(), adminId: null);
        $this->assertSame(10.0, $this->stockOf($salmon));
    }

    public function test_invalid_exchanges_create_nothing(): void
    {
        $salmon = $this->createStoreProduct('Salmon', 300);
        $order = $this->createDeliveredOrder(lines: [[$salmon, 2, 300]]);
        $line = $this->lineOf($order);
        $products = [['id' => $salmon, 'quantity' => 1, 'price' => 300]];

        $this->exchange(order: $order, returned: [$line => 0], products: $products, credit: 0);
        $this->exchange(order: $order, returned: [$line => 3], products: $products, credit: 0);
        $this->exchange(order: $order, returned: [$line => 1], products: $products, credit: 301);
        $this->exchange(order: $order, returned: [$line => 1], products: [['id' => 999, 'quantity' => 1, 'price' => 1]], credit: 0);
        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');
        $this->exchange(order: $order, returned: [$line => 1], products: $products, credit: 0);

        $this->assertSame(0, OrderExchange::count());
        $this->assertSame(1, Order::count());
    }

    public function test_items_are_exchanged_once_unless_the_new_order_is_canceled(): void
    {
        $salmon = $this->createStoreProduct('Salmon', 300);
        $order = $this->createDeliveredOrder(lines: [[$salmon, 2, 300]]);
        $products = [['id' => $salmon, 'quantity' => 1, 'price' => 300]];
        $service = app(OrderExchangeService::class);

        $this->exchange(order: $order, returned: [$this->lineOf($order) => 2], products: $products, credit: 0);
        $this->assertTrue($service->getExchangeableLines(order: $order->fresh())->isEmpty());

        $this->changeOrderStatus(order: Order::findOrFail(OrderExchange::sole()->exchange_order_id), status: 'canceled');

        $this->assertSame(2, $service->getExchangeableLines(order: $order->fresh())->sole()['quantity']);
        $this->assertSame(0, app(WarehouseOrderService::class)->countPendingReturns());
    }

    public function test_only_admins_and_customer_service_exchange_orders(): void
    {
        $salmon = $this->createStoreProduct('Salmon', 300);
        $order = $this->createDeliveredOrder(lines: [[$salmon, 1, 300]]);
        $exchange = [$order, [$this->lineOf($order) => 1], [['id' => $salmon, 'quantity' => 1, 'price' => 300]], 300, 0];

        $this->exchange(...[...$exchange, DeliveryManAppRole::DeliveryMan])->assertForbidden();
        $this->exchange(...[...$exchange, DeliveryManAppRole::WarehouseSupervisor])->assertForbidden();
        $this->assertSame(0, OrderExchange::count());

        $this->exchange(...[...$exchange, DeliveryManAppRole::Admin])->assertOk();
        $this->assertSame(1, OrderExchange::count());
    }

    public function test_the_app_gets_what_can_be_exchanged_and_the_exchanges_of_both_orders(): void
    {
        $salmon = $this->createStoreProduct('Salmon', 300);
        $order = $this->createDeliveredOrder(lines: [[$salmon, 3, 300]]);
        $service = app(OrderExchangeService::class);
        $this->exchange(order: $order, returned: [$this->lineOf($order) => 1], products: [['id' => $salmon, 'quantity' => 1, 'price' => 100]], credit: 300);
        $exchangeOrder = Order::findOrFail(OrderExchange::sole()->exchange_order_id);

        $oldOrderData = json_decode(json_encode($service->getAppOrderExchangeData(order: $order->fresh())), true);
        $newOrderData = json_decode(json_encode($service->getAppOrderExchangeData(order: $exchangeOrder)), true);

        $this->assertSame([['id' => $this->lineOf($order), 'quantity' => 2, 'unit_price' => 300]], $oldOrderData['exchangeable_items']);
        $this->assertSame([], $newOrderData['exchangeable_items'], 'An order still on its way is edited, not exchanged.');
        $this->assertSame($oldOrderData['exchanges'], $newOrderData['exchanges']);
        $this->assertSame(['order_id' => $order->id, 'exchange_order_id' => $exchangeOrder->id, 'exchange_order_status' => 'confirmed', 'refund_amount' => 200, 'return_status' => 'return_pending', 'items' => [['name' => 'Product', 'variant' => null, 'quantity' => 1]]], $newOrderData['exchanges'][0]);
        $this->assertStringContainsString('استلم من العميل: 1 × Product', $exchangeOrder->order_note, 'The delivery man reads what to take in Arabic, whatever language staff use.');
        $this->assertStringContainsString('رجّع للعميل: 200', $exchangeOrder->order_note);
    }

    public function test_items_that_did_not_come_back_stay_out(): void
    {
        $salmon = $this->createStoreProduct('Salmon', 300);
        $this->setStock(productId: $salmon, quantity: 5);
        $order = $this->createDeliveredOrder(lines: [[$salmon, 2, 300]]);
        $this->exchange(order: $order, returned: [$this->lineOf($order) => 1], products: [['id' => $salmon, 'quantity' => 1, 'price' => 300]], credit: 300);

        $this->actingAsAdmin()->post(route('admin.warehouse.exchange-returns.not-returned', ['id' => OrderExchange::sole()->id]));

        $this->assertSame(3.0, $this->stockOf($salmon));
        $this->assertSame(WarehouseDispatchStatus::NotReturned, OrderExchange::sole()->return_status);
    }

    private ?Admin $admin = null;

    private function actingAsAdmin(): static
    {
        return $this->actingAs($this->admin ??= $this->createAdmin(), 'admin');
    }

    private function exchange(Order $order, array $returned, array $products, float $credit, float $shippingCost = 0, DeliveryManAppRole $role = DeliveryManAppRole::CustomerService): TestResponse
    {
        return $this->postJson(self::EXCHANGE_URL, [
            'order_id' => $order->id,
            'returned' => array_map(fn (int $lineId, int $quantity) => ['id' => $lineId, 'quantity' => $quantity], array_keys($returned), $returned),
            'products' => $products,
            'credit' => $credit,
            'shipping_cost' => $shippingCost,
        ], $this->authHeader($role));
    }

    private function authHeader(DeliveryManAppRole $role): array
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Staff', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return ['Authorization' => 'Bearer ' . $token];
    }

    private function lineOf(Order $order): int
    {
        return (int)OrderDetail::where('order_id', $order->id)->value('id');
    }

    private function createDeliveredOrder(array $lines): Order
    {
        $order = $this->createOrder(lines: array_map(fn (array $line) => [$line[0], $line[1]], $lines));
        foreach ($lines as [$productId, , $price]) {
            DB::table('order_details')->where(['order_id' => $order->id, 'product_id' => $productId])->update(['price' => $price, 'product_details' => json_encode(['name' => 'Product'])]);
        }
        $this->makeDelivered($order);

        return $order;
    }

    private function makeDelivered(Order $order): void
    {
        DB::table('orders')->where('id', $order->id)->update([
            'shipping_address_data' => json_encode(['contact_person_name' => 'Mona', 'phone' => '01000000000']),
        ]);
        $this->changeOrderStatus(order: $order, status: 'delivered');
    }

    private function createStoreProduct(string $name, float $price): int
    {
        $productId = $this->createProduct($name);
        DB::table('products')->where('id', $productId)->update(['unit_price' => $price]);

        return $productId;
    }

    private function addOrderCreationColumns(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('added_by')->default('admin');
            $table->unsignedBigInteger('user_id')->default(1);
            $table->text('variation')->nullable();
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->string('discount_type')->default('flat');
            $table->integer('current_stock')->default(100);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('seller_id')->default(1);
            $table->string('seller_is')->default('admin');
            $table->string('order_type')->default('default_type');
            foreach (['customer_type', 'payment_method', 'coupon_code', 'shipping_responsibility', 'extra_discount_type', 'verification_code', 'shipping_address', 'area'] as $column) {
                $table->string($column)->nullable();
            }
            foreach (['refer_and_earn_discount', 'admin_commission', 'total_tax_amount', 'init_order_amount'] as $column) {
                $table->decimal($column, 12, 2)->default(0);
            }
            $table->boolean('is_guest')->default(0);
            $table->boolean('is_shipping_free')->default(0);
            $table->text('order_note')->nullable();
            $table->text('shipping_address_data')->nullable();
        });
        Schema::table('order_details', function (Blueprint $table) {
            $table->unsignedBigInteger('seller_id')->nullable();
            foreach (['discount_type', 'tax_model', 'variation', 'delivery_status', 'payment_status'] as $column) {
                $table->string($column)->nullable();
            }
            $table->decimal('tax', 12, 2)->default(0);
            $table->unsignedBigInteger('shipping_method_id')->nullable();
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
        Schema::create('storages', function (Blueprint $table) {
            $table->id();
            $table->string('data_type');
            $table->unsignedBigInteger('data_id');
            $table->string('key')->nullable();
            $table->string('value')->nullable();
        });
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('delivery_man_id')->nullable();
        });
        Schema::create('stock_clearance_setups', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_active')->default(1);
            $table->string('offer_active_time')->nullable();
            $table->time('offer_active_range_start')->nullable();
            $table->time('offer_active_range_end')->nullable();
            $table->date('duration_start_date')->nullable();
            $table->date('duration_end_date')->nullable();
        });
        Schema::create('stock_clearance_products', function (Blueprint $table) {
            $table->unsignedBigInteger('setup_id')->nullable();
            $table->string('added_by')->default('admin');
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->boolean('is_active')->default(1);
        });
    }
}
