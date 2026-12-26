<?php

namespace Tests\Feature;

use App\Enums\DeliveryZone;
use App\Http\Controllers\RestAPI\v1\CartController;
use App\Http\Controllers\RestAPI\v1\OrderController;
use App\Http\Controllers\RestAPI\v1\ShippingMethodController;
use App\Models\BusinessSetting;
use App\Models\Cart;
use App\Models\CartShipping;
use App\Models\Product;
use App\Models\ShippingAddress;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\DeliveryZoneService;
use App\Utils\CartManager;
use App\Utils\Helpers;
use App\Utils\OrderManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Cairo, Giza and the towns next to them have one delivery price, the other governorates another.
 * The released app adds up its own total, so what the API tells it must equal what the order saves.
 */
class DeliveryZoneShippingTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_26_100000_add_delivery_zone_to_shipping_methods_table.php';
    private const CAIRO_PRICE = 75;
    private const GOVERNORATES_PRICE = 120;
    private const FREE_DELIVERY_OVER = 3000;
    private const CART_GROUP = 'group';

    private const CAIRO = ['address' => 'شارع 9، المعادي', 'city' => '', 'latitude' => '29.9602', 'longitude' => '31.2569'];
    private const ALEXANDRIA = ['address' => 'سموحة، الإسكندرية', 'city' => '', 'latitude' => '31.2156', 'longitude' => '29.9553'];
    private const UNKNOWN = ['address' => 'شارع 5', 'city' => '', 'latitude' => '0', 'longitude' => '0'];

    private DeliveryZoneService $deliveryZoneService;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->putSettings(['shipping_method' => 'inhouse_shipping', 'free_delivery_status' => 1, 'free_delivery_responsibility' => 'admin', 'free_delivery_over_amount' => self::FREE_DELIVERY_OVER, 'business_mode' => 'single']);
        ShippingMethod::unguarded(fn () => ShippingMethod::create(['creator_id' => 1, 'creator_type' => 'admin', 'title' => 'Delivery', 'cost' => self::CAIRO_PRICE, 'duration' => '1 day', 'status' => 1]));
        $this->artisan('migrate', ['--path' => self::MIGRATION])->assertSuccessful();

        $this->deliveryZoneService = app(DeliveryZoneService::class);
        $this->customer = User::forceCreate(['f_name' => 'Buyer', 'email' => 'buyer@gmail.com']);
        $this->actingAs($this->customer, 'customer');
        request()->setUserResolver(fn () => $this->customer);
    }

    #[DataProvider('addresses')]
    public function test_the_zone_is_read_from_the_address_text_then_from_the_map(?string $city, ?string $address, string $latitude, string $longitude, ?DeliveryZone $zone): void
    {
        $this->assertSame($zone, $this->deliveryZoneService->detect(address: compact('city', 'address', 'latitude', 'longitude')));
    }

    public static function addresses(): array
    {
        $cairo = DeliveryZone::GreaterCairo;
        $governorates = DeliveryZone::Governorates;

        return [
            'Cairo by city' => ['القاهرة', 'شارع ٩', '0', '0', $cairo],
            'Giza by city' => ['Giza Governorate', 'Haram', '0', '0', $cairo],
            'Cairo by text only' => [null, 'مدينة نصر، القاهرة', '0', '0', $cairo],
            'Maadi by map' => ['', 'شارع 9', '29.9602', '31.2569', $cairo],
            '6th of October by map' => ['', 'الحي الأول', '29.9600', '30.9200', $cairo],
            'New Capital by map' => ['', 'R7', '30.0000', '31.7500', $cairo],
            'El Ayyat by map' => ['', 'شارع البحر', '29.6200', '31.2600', $cairo],
            'El Obour' => ['', 'العبور، محافظة القليوبية', '30.2280', '31.4700', $cairo],
            'Shubra El Kheima' => ['', 'شبرا الخيمة، القليوبية', '30.1286', '31.2422', $cairo],
            'El Khosous without a map point' => ['', 'الخصوص، القليوبية', '0', '0', $cairo],
            'edge of Qalyubia by map' => ['القليوبية', 'شارع 1', '30.1450', '31.2900', $cairo],
            'Banha' => ['', 'بنها، القليوبية', '30.4660', '31.1840', $governorates],
            'Qalyub by map' => ['', 'شارع 1', '30.1800', '31.2050', $governorates],
            '10th of Ramadan by map' => ['', 'المجاورة 5', '30.3000', '31.7500', $governorates],
            'Fayoum by map' => ['', 'شارع 1', '29.3100', '30.8400', $governorates],
            'Alexandria by map' => ['', 'شارع 1', '31.2156', '29.9553', $governorates],
            'Tanta by text' => [null, 'طنطا، شارع البحر', '0', '0', $governorates],
            'typed governorate beats a pin left on Cairo' => ['القاهرة', 'محافظة المنوفية، شبين الكوم', '30.0444', '31.2357', $governorates],
            'unknown' => ['', 'شارع 5', '0', '0', null],
            'outside Egypt' => ['Egypt', 'street', '24.7136', '46.6753', null],
            'empty' => [null, null, '', '', null],
        ];
    }

    public function test_the_migration_changes_nothing_until_the_governorates_method_is_switched_on(): void
    {
        $this->assertFalse($this->deliveryZoneService->isEnabled());
        $this->assertSame([self::CAIRO_PRICE], $this->getAppMethods()->pluck('cost')->map(fn ($cost) => (int)$cost)->all());

        $this->addAddress(self::ALEXANDRIA);
        $this->fillCart(amount: self::FREE_DELIVERY_OVER);
        $this->chooseMethod(zone: DeliveryZone::GreaterCairo);
        $this->assertNull($this->deliveryZoneService->getMismatchMessage(address: self::ALEXANDRIA));
        $this->assertSame(1, OrderManager::getFreeDeliveryOrderAmountArray(self::CART_GROUP)['status']);
        $this->assertSavedDelivery(cost: self::CAIRO_PRICE, discount: self::CAIRO_PRICE);
    }

    public function test_the_method_of_the_latest_address_is_offered_first(): void
    {
        $this->enableZones();
        $this->assertSame(DeliveryZone::GreaterCairo, $this->getAppMethods()->first()->delivery_zone, 'Without an address');

        $this->addAddress(self::ALEXANDRIA);
        $this->assertSame(DeliveryZone::Governorates, $this->getAppMethods()->first()->delivery_zone);

        $this->addAddress(self::CAIRO);
        $this->assertSame(DeliveryZone::GreaterCairo, $this->getAppMethods()->first()->delivery_zone);
    }

    #[DataProvider('deliveries')]
    public function test_the_cost_shown_in_the_app_is_the_cost_saved_on_the_order(DeliveryZone $zone, int $amount, int $shownCost, int $savedCost, int $savedDiscount): void
    {
        $this->enableZones();
        $this->fillCart(amount: $amount);
        $this->chooseMethod(zone: $zone);

        $chosen = app(ShippingMethodController::class)->chosen_shipping_methods(request())->getData(true)[0];
        $this->assertEquals($shownCost, $chosen['shipping_cost']);
        $this->assertEquals($shownCost, $this->getAppMethods()->firstWhere('delivery_zone', $zone)->cost);
        $this->assertSame(0, $chosen['free_delivery_status'], 'The app ignores a method change while the offer is reported as on.');

        $this->assertSavedDelivery(cost: $savedCost, discount: $savedDiscount);
        $this->assertSame($shownCost, $savedCost - $savedDiscount);
    }

    public static function deliveries(): array
    {
        return [
            'Cairo' => [DeliveryZone::GreaterCairo, 500, self::CAIRO_PRICE, self::CAIRO_PRICE, 0],
            'Cairo with free delivery' => [DeliveryZone::GreaterCairo, self::FREE_DELIVERY_OVER, 0, self::CAIRO_PRICE, self::CAIRO_PRICE],
            'governorates' => [DeliveryZone::Governorates, 500, self::GOVERNORATES_PRICE, self::GOVERNORATES_PRICE, 0],
            'governorates get no free delivery' => [DeliveryZone::Governorates, self::FREE_DELIVERY_OVER, self::GOVERNORATES_PRICE, self::GOVERNORATES_PRICE, 0],
        ];
    }

    public function test_the_app_order_is_refused_until_the_price_of_the_address_is_chosen(): void
    {
        $this->enableZones();
        $this->fillCart(amount: 500);
        $this->chooseMethod(zone: DeliveryZone::GreaterCairo);
        $request = Request::create('/', 'GET', ['address_id' => $this->addAddress(self::ALEXANDRIA)->id]);
        $request->setUserResolver(fn () => $this->customer);

        foreach (['place_order', 'placeOrderByOfflinePayment', 'placeOrderByWallet'] as $endpoint) {
            $response = app(OrderController::class)->{$endpoint}($request);
            $this->assertSame(403, $response->getStatusCode(), $endpoint);
            $this->assertStringContainsString('governorates', $response->getData(true)['message'], $endpoint);
        }

        $this->chooseMethod(zone: DeliveryZone::Governorates);
        $this->assertNull($this->deliveryZoneService->getMismatchMessage(address: self::ALEXANDRIA));
        $this->assertNotNull($this->deliveryZoneService->getMismatchMessage(address: self::CAIRO));
    }

    public function test_an_unknown_address_keeps_the_choice_of_the_customer(): void
    {
        $this->enableZones();
        $this->fillCart(amount: 500);

        foreach (DeliveryZone::cases() as $zone) {
            $this->chooseMethod(zone: $zone);
            $this->assertNull($this->deliveryZoneService->getMismatchMessage(address: self::UNKNOWN));
            $this->assertFalse($this->deliveryZoneService->applyAddressToCart(address: self::UNKNOWN));
        }
    }

    public function test_the_website_gives_the_cart_the_price_of_the_address(): void
    {
        $this->enableZones();
        $this->fillCart(amount: self::FREE_DELIVERY_OVER);
        $this->chooseMethod(zone: DeliveryZone::GreaterCairo);

        $this->assertTrue($this->deliveryZoneService->applyAddressToCart(address: self::ALEXANDRIA));
        $this->assertFalse($this->deliveryZoneService->applyAddressToCart(address: self::ALEXANDRIA), 'Already priced');
        $this->assertSavedDelivery(cost: self::GOVERNORATES_PRICE, discount: 0);

        $this->assertTrue($this->deliveryZoneService->applyAddressToCart(address: self::CAIRO));
        $this->assertSavedDelivery(cost: self::CAIRO_PRICE, discount: self::CAIRO_PRICE);
    }

    public function test_buy_now_without_a_chosen_method_tells_the_app_the_delivery_cost(): void
    {
        $this->enableZones();
        $this->fillCart(amount: 500);
        $this->chooseMethod(zone: DeliveryZone::Governorates);
        $cartResponse = ['cart' => ['cart_group_id' => self::CART_GROUP, 'shipping_cost' => 0, 'free_delivery_order_amount' => OrderManager::getFreeDeliveryOrderAmountArray(self::CART_GROUP)]];
        $withDeliveryCost = fn (array $input) => (new ReflectionMethod(CartController::class, 'withDeliveryCostForApp'))
            ->invoke(app(CartController::class), $cartResponse, new Request($input));

        $this->assertEquals(self::GOVERNORATES_PRICE, $withDeliveryCost(['buy_now' => 1])['cart']['shipping_cost']);
        $this->assertEquals(0, $withDeliveryCost(['buy_now' => 1, 'shipping_method_id' => 2])['cart']['shipping_cost'], 'The app already counts the method it sent.');
        $this->assertEquals(0, $withDeliveryCost(['buy_now' => 0])['cart']['shipping_cost']);
    }

    private function enableZones(): void
    {
        ShippingMethod::where('delivery_zone', DeliveryZone::Governorates)->update(['status' => 1, 'cost' => self::GOVERNORATES_PRICE]);
    }

    private function getAppMethods(): Collection
    {
        return $this->deliveryZoneService->getMethodsForApp(shippingMethods: Helpers::getShippingMethods(seller_id: 1, type: 'admin'));
    }

    private function chooseMethod(DeliveryZone $zone): void
    {
        ShippingMethodController::insert_into_cart_shipping(new Request(['cart_group_id' => self::CART_GROUP, 'id' => ShippingMethod::where('delivery_zone', $zone)->value('id')]));
    }

    private function assertSavedDelivery(int $cost, int $discount): void
    {
        $order = OrderManager::getVendorWiseCartList(data: ['coupon_code' => '', 'requestObj' => request()])[self::CART_GROUP];

        $this->assertEquals($cost, $order['shipping_cost']);
        $this->assertEquals($discount, $order['free_delivery_discount']);
        $this->assertEquals(CartManager::getOnlyCartProductPriceGrandTotal(cartGroupId: self::CART_GROUP, type: 'checked') + $cost - $discount, $order['order_amount']);
    }

    private function addAddress(array $address): ShippingAddress
    {
        return ShippingAddress::forceCreate([...$address, 'customer_id' => $this->customer->id, 'is_guest' => 0]);
    }

    private function fillCart(int $amount): void
    {
        $product = Product::forceCreate(['added_by' => 'admin', 'user_id' => 1, 'name' => 'Salmon', 'slug' => 'salmon', 'product_type' => 'physical', 'unit_price' => $amount, 'current_stock' => 10, 'variation' => '[]', 'status' => 1, 'request_status' => 1]);
        Cart::forceCreate(['customer_id' => $this->customer->id, 'is_guest' => 0, 'cart_group_id' => self::CART_GROUP, 'product_id' => $product->id, 'product_type' => 'physical', 'quantity' => 1, 'price' => $amount, 'is_checked' => 1, 'seller_id' => 1, 'seller_is' => 'admin']);
        Cache::forget('cache_cart_list_for_customer_' . $this->customer->id);
    }

    private function putSettings(array $settings): void
    {
        foreach ($settings as $type => $value) {
            Cache::forget($type);
        }
        Cache::put(CACHE_BUSINESS_SETTINGS_TABLE, collect($settings)->map(fn ($value, $type) => (new BusinessSetting())->forceFill(['type' => $type, 'value' => (string)$value]))->values());
    }

    private function createTables(): void
    {
        $tables = [
            'shipping_methods' => ['creator_id', 'creator_type', 'title', 'cost', 'duration', 'status'],
            'shipping_types' => ['seller_id', 'shipping_type'],
            'cart_shippings' => ['cart_group_id', 'shipping_method_id', 'shipping_cost'],
            'shipping_addresses' => ['customer_id', 'is_guest', 'address', 'city', 'latitude', 'longitude'],
            'users' => ['f_name', 'email', 'image'],
            'products' => ['added_by', 'user_id', 'name', 'slug', 'product_type', 'unit_price', 'current_stock', 'variation', 'status', 'request_status', 'brand_id', 'category_id'],
            'carts' => ['customer_id', 'is_guest', 'cart_group_id', 'product_id', 'product_type', 'variant', 'quantity', 'price', 'is_checked', 'seller_id', 'seller_is', 'shipping_type'],
            'sellers' => ['status'],
            'storages' => ['data_type', 'data_id', 'key', 'value'],
            'translations' => ['translationable_type', 'translationable_id', 'locale', 'key', 'value'],
            'reviews' => ['product_id', 'delivery_man_id', 'status'],
            'digital_product_variations' => ['product_id'],
            'stock_clearance_products' => ['product_id', 'setup_id', 'is_active', 'added_by'],
            'stock_clearance_setups' => ['is_active', 'duration_start_date', 'duration_end_date', 'offer_active_time', 'offer_active_range_start', 'offer_active_range_end'],
            'taxes' => ['is_active'],
            'taxables' => ['taxable_type', 'taxable_id', 'system_tax_setup_id', 'tax_id'],
            'coupons' => ['code'],
            'orders' => ['customer_id', 'is_guest', 'order_status', 'payment_status', 'order_group_id'],
            'referral_customers' => ['user_id', 'is_used'],
            'lucky_wheel_won_gifts' => ['customer_id', 'order_id'],
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
                $table->timestamps();
            });
        }
        foreach (['discount', 'tax', 'shipping_cost'] as $amountColumn) {
            Schema::table('carts', fn (Blueprint $table) => $table->decimal($amountColumn)->default(0));
            Schema::table('products', fn (Blueprint $table) => $table->decimal($amountColumn)->default(0));
        }
        Schema::table('products', fn (Blueprint $table) => $table->string('discount_type')->default('flat'));
    }
}
