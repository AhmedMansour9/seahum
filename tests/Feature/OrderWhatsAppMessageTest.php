<?php

namespace Tests\Feature;

use App\Enums\DeliveryZone;
use App\Models\BusinessSetting;
use App\Models\Order;
use App\Services\AppFreeDeliveryOfferService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderWhatsAppMessageTest extends TestCase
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
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_guest')->default(1);
            $table->string('order_source')->nullable();
            $table->decimal('shipping_cost', 40, 20)->default(0);
            $table->decimal('discount_amount', 40, 20)->default(0);
            $table->text('shipping_address_data')->nullable();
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
        BusinessSetting::insert(['type' => 'currency_model', 'value' => 'single_currency']);
    }

    public function test_message_contains_customer_items_total_and_delivery_area(): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'shipping_cost' => 45.5,
            'shipping_address_data' => json_encode(['contact_person_name' => 'Ahmed Mansour', 'address' => 'ain shams', 'city' => 'Cairo']),
        ]);
        DB::table('order_details')->insert([
            ['order_id' => $orderId, 'product_details' => json_encode(['name' => 'Sweet Chili 740 ml']), 'qty' => 1, 'price' => 190],
            ['order_id' => $orderId, 'product_details' => json_encode(['name' => 'Smoked Salmon']), 'qty' => 2, 'price' => 0],
        ]);

        $message = getOrderWhatsAppMessage(order: Order::with('details')->findOrFail($orderId));

        $this->assertStringContainsString('مرحبًا Ahmed Mansour ✨', $message);
        $this->assertStringContainsString("• Sweet Chili 740 ml × 1\n• Smoked Salmon × 2\n", $message);
        $this->assertStringContainsString('*الإجمالي:* 235.50 ج.م', $message);
        $this->assertStringContainsString('*التوصيل إلى:* ain shams', $message);
        $this->assertStringContainsString('https://app.sea-hum.store', $message);
        $this->assertStringNotContainsString('WELCOME100', $message);
        $this->assertStringNotContainsString('caviar', $message);
        $this->assertStringNotContainsString('{', $message);
    }

    #[DataProvider('customersAndTheAppOffer')]
    public function test_the_app_offer_is_promoted_to_cairo_and_giza_customers_who_did_not_use_the_app(string $orderSource, string $city, string $offerEnd, bool $isPromoted): void
    {
        $this->travelTo('2026-12-28 13:00');
        $this->createDeliveryPrices();
        BusinessSetting::insert(['type' => AppFreeDeliveryOfferService::SETTING, 'value' => json_encode(['status' => 1, 'start_date' => '2026-12-26', 'end_date' => $offerEnd])]);
        $orderId = DB::table('orders')->insertGetId([
            'order_source' => $orderSource,
            'shipping_address_data' => json_encode(['contact_person_name' => 'Mona', 'address' => 'شارع 9', 'city' => $city]),
        ]);

        $message = getOrderWhatsAppMessage(order: Order::with('details')->findOrFail($orderId));

        $offer = "https://app.sea-hum.store\n\n🎁 *المرة الجاية وفّر 75 جنيه!*\nبعد الأوردر ده، أي أوردر جديد تطلبه من تطبيق SEA HUM توصيله مجاني لحد باب البيت 🚚\n(للقاهرة والجيزة)\n\n✅";
        $this->assertStringContainsString($isPromoted ? $offer : "https://app.sea-hum.store\n\n✅", $message);
        $this->assertStringNotContainsString('{', $message);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
     */
    public static function customersAndTheAppOffer(): array
    {
        return [
            'easy orders in cairo' => ['easy_orders', 'القاهرة', '2027-01-25', true],
            'website in giza' => ['website', 'الجيزة', '2027-01-25', true],
            'app in cairo' => ['app', 'القاهرة', '2027-01-25', false],
            'another governorate' => ['easy_orders', 'الإسكندرية', '2027-01-25', false],
            'unknown place' => ['easy_orders', '', '2027-01-25', false],
            'offer ended' => ['easy_orders', 'القاهرة', '2026-12-27', false],
        ];
    }

    private function createDeliveryPrices(): void
    {
        Schema::create('shipping_types', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id');
            $table->string('shipping_type');
        });
        Schema::create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->string('creator_type');
            $table->boolean('status');
            $table->decimal('cost');
            $table->string('delivery_zone')->nullable();
        });
        DB::table('shipping_methods')->insert([
            ['creator_type' => 'admin', 'status' => 1, 'cost' => 75, 'delivery_zone' => DeliveryZone::GreaterCairo->value],
            ['creator_type' => 'admin', 'status' => 1, 'cost' => 120, 'delivery_zone' => DeliveryZone::Governorates->value],
        ]);
    }

    public function test_chat_url_carries_the_encoded_message(): void
    {
        $this->assertSame('https://wa.me/201012345678?text=%D9%85%D8%B1%D8%AD%D8%A8%D8%A7%20%2A1%2A', getWhatsAppChatUrl(phone: '01012345678', message: 'مرحبا *1*'));
    }
}
