<?php

namespace Tests\Feature;

use App\Models\OrderFreeGift;
use App\Services\MobileFirstOrderGiftService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A first order placed on the website from a phone, guest or not, gets a free salmon pack.
 */
class MobileFirstOrderGiftTest extends TestCase
{
    private const PHONE_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148';
    private const DESKTOP_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('phone')->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function ($table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_source')->default('app');
            $table->string('order_status')->default('pending');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->boolean('is_guest')->default(1);
            $table->text('shipping_address_data')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_12_01_062901_create_order_free_gifts_table.php'))->up();
        config(['mobile_first_order_gift.enabled' => true, 'mobile_first_order_gift.gift_name' => 'باكت سلمون 50 جم']);
    }

    private function createOrder(string $phone, string $source = 'website', ?int $customerId = null, string $status = 'pending'): int
    {
        return DB::table('orders')->insertGetId([
            'order_source' => $source,
            'order_status' => $status,
            'customer_id' => $customerId,
            'is_guest' => $customerId ? 0 : 1,
            'shipping_address_data' => json_encode(['phone' => $phone, 'contact_person_name' => 'Mona']),
        ]);
    }

    private function attach(int $orderId, string $userAgent = self::PHONE_USER_AGENT): ?OrderFreeGift
    {
        return app(MobileFirstOrderGiftService::class)->attachToFirstPhoneOrder(
            orderIds: [$orderId],
            request: Request::create('/checkout-complete', 'GET', server: ['HTTP_USER_AGENT' => $userAgent]),
        );
    }

    public function test_a_guest_first_website_order_from_a_phone_gets_the_gift(): void
    {
        $orderId = $this->createOrder(phone: '01011112222');

        $gift = $this->attach(orderId: $orderId);

        $this->assertNotNull($gift);
        $this->assertSame('باكت سلمون 50 جم', OrderFreeGift::where('order_id', $orderId)->sole()->name);
    }

    public function test_no_gift_when_the_phone_ordered_before_in_any_format_or_source(): void
    {
        $this->createOrder(phone: '+201011112222', source: 'easy_orders');
        $orderId = $this->createOrder(phone: '01011112222');

        $this->assertNull($this->attach(orderId: $orderId));
        $this->assertSame(0, OrderFreeGift::count());
    }

    public function test_a_canceled_earlier_order_does_not_use_up_the_gift(): void
    {
        $this->createOrder(phone: '01011112222', status: 'canceled');

        $this->assertNotNull($this->attach(orderId: $this->createOrder(phone: '01011112222')));
    }

    public function test_no_gift_for_a_registered_customer_who_ordered_before_with_another_phone(): void
    {
        $customerId = DB::table('users')->insertGetId(['phone' => '01099998888']);
        $this->createOrder(phone: '01055556666', source: 'app', customerId: $customerId);

        $this->assertNull($this->attach(orderId: $this->createOrder(phone: '01011112222', customerId: $customerId)));
    }

    public function test_no_gift_from_a_computer_from_the_app_or_when_switched_off(): void
    {
        $this->assertNull($this->attach(orderId: $this->createOrder(phone: '01011112222'), userAgent: self::DESKTOP_USER_AGENT));
        $this->assertNull($this->attach(orderId: $this->createOrder(phone: '01033334444', source: 'app')));

        config(['mobile_first_order_gift.enabled' => false]);
        $this->assertNull($this->attach(orderId: $this->createOrder(phone: '01077778888')));
    }

    public function test_the_gift_is_attached_once_per_order(): void
    {
        $orderId = $this->createOrder(phone: '01011112222');

        $this->attach(orderId: $orderId);
        $this->attach(orderId: $orderId);

        $this->assertSame(1, OrderFreeGift::where('order_id', $orderId)->count());
    }

    public function test_orders_are_checked_right_after_they_are_placed(): void
    {
        $this->assertStringContainsString(
            'app(MobileFirstOrderGiftService::class)->attachToFirstPhoneOrder(orderIds: $orderPlacedIds, request: request());',
            file_get_contents(app_path('Utils/OrderManager.php')),
        );
    }
}
