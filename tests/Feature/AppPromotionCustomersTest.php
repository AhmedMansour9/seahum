<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Enums\DeliveryZone;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\AppPromotionCustomer;
use App\Models\BusinessSetting;
use App\Services\AppFreeDeliveryOfferService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Admins tell customers who never ordered from the customer app about it, from the delivery app.
 */
class AppPromotionCustomersTest extends TestCase
{
    private const ENDPOINT = '/api/v2/delivery-man/staff/app-promotion';

    private const COMMAND = 'app-promotion:refresh-customers';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->travelTo('2026-12-28 13:00');
        $this->setOfferEnd('2027-01-25');
        foreach ([DeliveryZone::GreaterCairo->value => 75, DeliveryZone::Governorates->value => 120] as $zone => $cost) {
            DB::table('shipping_methods')->insert(['title' => $zone, 'cost' => $cost, 'delivery_zone' => $zone]);
        }
        config(['app_promotion.daily_limit' => 2]);
    }

    #[DataProvider('customersNotToTell')]
    public function test_only_cairo_and_giza_customers_who_never_used_the_app_are_listed(array $order, array $laterOrder = [], array $user = []): void
    {
        $this->createOrder(['phone' => '01011111111', 'name' => 'Mona Adel']);
        $this->createOrder($order + ['phone' => '01022222222']);
        if ($laterOrder) {
            $this->createOrder($laterOrder + ['phone' => '01022222222']);
        }
        if ($user) {
            DB::table('users')->insert($user);
        }

        $this->refreshList();

        $this->assertSame(['1011111111'], AppPromotionCustomer::pluck('phone')->all());
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function customersNotToTell(): array
    {
        return [
            'another governorate' => [['city' => 'الإسكندرية', 'address' => 'سموحة']],
            'nothing delivered' => [['order_status' => 'canceled']],
            'ordered from the app' => [[], ['order_source' => 'app', 'order_status' => 'delivered']],
            'open order' => [[], ['order_status' => 'confirmed']],
            'last order failed' => [[], ['order_status' => 'failed']],
            'has the app on the phone' => [[], [], ['id' => 5, 'phone' => '+201022222222', 'cm_firebase_token' => 'token']],
            'ordered from the app to another phone' => [[], ['phone' => '01033333333', 'order_source' => 'app', 'customer_id' => 5, 'is_guest' => 0], ['id' => 5, 'phone' => '+201022222222', 'cm_firebase_token' => null]],
            'bad phone' => [['phone' => '0222222222']],
        ];
    }

    public function test_an_admin_messages_a_few_customers_a_day(): void
    {
        $headers = $this->signIn(role: DeliveryManAppRole::Admin);
        foreach (['01011111111' => '2026-12-20', '01022222222' => '2026-12-21', '01033333333' => '2026-12-01'] as $phone => $date) {
            $this->createOrder(['phone' => $phone, 'created_at' => "{$date} 12:00:00"]);
        }
        $this->createOrder(['phone' => '٠١٠٣٣٣٣٣٣٣٣', 'name' => 'د. سارة محمود', 'created_at' => '2026-12-02 12:00:00']);
        $this->refreshList();

        $response = $this->getJson(self::ENDPOINT, $headers)->assertOk()
            ->assertJsonPath('is_running', true)
            ->assertJsonPath('counts', ['total' => 3, 'waiting' => 3, 'messaged' => 0, 'ordered' => 0])
            ->assertJsonPath('customers.*.phone', ['01033333333', '01022222222'])
            ->assertJsonPath('customers.0.delivered_orders_count', 2);
        $this->assertStringStartsWith('أهلًا د. سارة 🌊', $response->json('customers.0.message'));
        $this->assertStringContainsString('هتوفر 75 جنيه', $response->json('customers.0.message'));
        $this->assertStringNotContainsString('{', $response->json('customers.0.message'));

        [$firstId, $secondId] = $response->json('customers.*.id');
        $lastId = AppPromotionCustomer::where('phone', '1011111111')->value('id');
        $this->markSent($firstId, $headers)->assertOk()->assertJsonPath('customer.status', 'sent')->assertJsonPath('messaged_today', 1);
        $this->markSent($firstId, $headers)->assertConflict();
        $this->markSent($secondId, $headers)->assertOk();
        $this->markSent($lastId, $headers)->assertConflict();
        $this->getJson(self::ENDPOINT, $headers)->assertOk()->assertJsonCount(0, 'customers')->assertJsonPath('counts.waiting', 1);

        $this->travelTo('2026-12-29 09:00');
        $this->refreshList();
        $this->getJson(self::ENDPOINT, $headers)->assertOk()->assertJsonPath('customers.*.id', [$lastId])->assertJsonPath('messaged_today', 0);
        $this->getJson(self::ENDPOINT . '?tab=messaged&limit=1&offset=2', $headers)->assertOk()->assertJsonPath('total_size', 2)->assertJsonCount(1, 'customers');
    }

    public function test_the_result_of_a_message_is_kept_and_can_be_undone(): void
    {
        $headers = $this->signIn(role: DeliveryManAppRole::Admin);
        $this->createOrder(['phone' => '01011111111']);
        $this->refreshList();
        $customerId = AppPromotionCustomer::value('id');
        $setResult = fn (?string $status) => $this->putJson(self::ENDPOINT . '/result', ['customer_id' => $customerId, 'status' => $status], $headers);

        $this->markSent($customerId, $headers)->assertOk();
        $setResult('opted_out')->assertOk()->assertJsonPath('customer.status', 'opted_out')->assertJsonPath('messaged_today', 1);
        $this->refreshList();
        $this->getJson(self::ENDPOINT, $headers)->assertJsonCount(0, 'customers');

        $setResult(null)->assertOk()->assertJsonPath('customer.status', null)->assertJsonPath('messaged_today', 0);
        $setResult('wrong_number')->assertOk()->assertJsonPath('messaged_today', 0);
        $setResult('delivered')->assertForbidden();
    }

    public function test_app_orders_after_the_message_are_counted(): void
    {
        $headers = $this->signIn(role: DeliveryManAppRole::Admin);
        $this->createOrder(['phone' => '01011111111']);
        $this->refreshList();
        $this->markSent(AppPromotionCustomer::value('id'), $headers)->assertOk();

        $this->travel(2)->hours();
        $this->createOrder(['phone' => '01011111111', 'order_source' => 'app', 'order_status' => 'canceled']);
        $this->refreshList();
        $this->getJson(self::ENDPOINT, $headers)->assertJsonPath('counts.ordered', 0);

        $orderId = $this->createOrder(['phone' => '01011111111', 'order_source' => 'app', 'order_status' => 'pending']);
        $this->refreshList();
        $this->getJson(self::ENDPOINT . '?tab=ordered', $headers)->assertJsonPath('counts.ordered', 1)->assertJsonPath('customers.0.app_order_id', $orderId);
        $this->getJson(self::ENDPOINT . '?tab=messaged', $headers)->assertJsonCount(0, 'customers');
    }

    public function test_nobody_is_messaged_once_the_offer_ends(): void
    {
        $headers = $this->signIn(role: DeliveryManAppRole::Admin);
        $this->createOrder(['phone' => '01011111111']);
        $this->refreshList();
        $this->setOfferEnd('2026-12-27');

        $this->getJson(self::ENDPOINT, $headers)->assertOk()->assertJsonPath('is_running', false)->assertJsonCount(0, 'customers');
        $this->markSent(AppPromotionCustomer::value('id'), $headers)->assertConflict();
    }

    #[DataProvider('otherRoles')]
    public function test_only_admins_see_the_customers(DeliveryManAppRole $role): void
    {
        $headers = $this->signIn(role: $role);

        $this->getJson(self::ENDPOINT, $headers)->assertForbidden();
        $this->markSent(1, $headers)->assertForbidden();
        $this->putJson(self::ENDPOINT . '/result', ['customer_id' => 1, 'status' => 'sent'], $headers)->assertForbidden();
    }

    /**
     * @return array<string, array{0: DeliveryManAppRole}>
     */
    public static function otherRoles(): array
    {
        return [
            'customer service' => [DeliveryManAppRole::CustomerService],
            'warehouse supervisor' => [DeliveryManAppRole::WarehouseSupervisor],
            'delivery man' => [DeliveryManAppRole::DeliveryMan],
        ];
    }

    #[DataProvider('names')]
    public function test_the_message_greets_by_first_name(?string $name, string $greeting): void
    {
        $headers = $this->signIn(role: DeliveryManAppRole::Admin);
        AppPromotionCustomer::create(['phone' => '1011111111', 'name' => $name]);

        $this->assertStringStartsWith("{$greeting} 🌊\n", str_replace("\r\n", "\n", $this->getJson(self::ENDPOINT, $headers)->json('customers.0.message')));
    }

    /**
     * @return array<int, array{0: ?string, 1: string}>
     */
    public static function names(): array
    {
        return [
            ['أحمد علي', 'أهلًا أحمد'], ['عبد الرحمن سعيد', 'أهلًا عبد الرحمن'], ['مهندس/ كريم', 'أهلًا م. كريم'], ['MONA adel', 'أهلًا Mona'],
            ['مي حسن', 'أهلًا مي'], ['شركة النور', 'أهلًا بيك'], ['م', 'أهلًا بيك'], ['.', 'أهلًا بيك'], [null, 'أهلًا بيك'],
        ];
    }

    public function test_the_list_is_updated_every_hour(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command, self::COMMAND));

        $this->assertSame('0 * * * *', $event->expression);
    }

    private function refreshList(): void
    {
        $this->artisan(self::COMMAND)->assertSuccessful();
    }

    /**
     * @param array<string, string> $headers
     */
    private function markSent(int $customerId, array $headers): TestResponse
    {
        return $this->putJson(self::ENDPOINT . '/mark-sent', ['customer_id' => $customerId], $headers);
    }

    private function setOfferEnd(string $date): void
    {
        BusinessSetting::updateOrInsert(['type' => AppFreeDeliveryOfferService::SETTING], ['value' => json_encode(['status' => 1, 'start_date' => '2026-12-26', 'end_date' => $date])]);
        clearWebConfigCacheKeys();
    }

    /**
     * @return array<string, string>
     */
    private function signIn(DeliveryManAppRole $role): array
    {
        $token = Str::random(50);
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Omar', 'app_role' => $role->value]);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return ['Authorization' => 'Bearer ' . $token];
    }

    /**
     * @param array<string, mixed> $attributes order columns, and the phone, name, city and address of its delivery
     */
    private function createOrder(array $attributes): int
    {
        $address = ['phone' => $attributes['phone'], 'contact_person_name' => $attributes['name'] ?? 'Mona Adel', 'city' => $attributes['city'] ?? 'القاهرة', 'address' => $attributes['address'] ?? 'مدينة نصر'];

        return DB::table('orders')->insertGetId(array_diff_key($attributes, array_flip(['phone', 'name', 'city', 'address'])) + [
            'order_status' => 'delivered',
            'order_source' => 'easy_orders',
            'shipping_address_data' => json_encode($address),
            'created_at' => now(),
        ]);
    }

    private function createTables(): void
    {
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('phone')->nullable();
            $table->string('cm_firebase_token')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->string('f_name')->nullable();
            $table->boolean('is_active')->default(1);
            $table->string('app_role')->default('delivery_man');
            $table->string('auth_token')->nullable();
            $table->string('app_language')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_man_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_man_id');
            $table->string('auth_token')->nullable();
            $table->string('app_language')->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->boolean('is_guest')->default(1);
            $table->string('order_type')->default('default_type');
            $table->string('order_status');
            $table->string('order_source')->nullable();
            $table->text('shipping_address_data')->nullable();
            $table->timestamps();
        });
        Schema::create('shipping_types', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->string('shipping_type')->nullable();
        });
        Schema::create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('creator_id')->default(1);
            $table->string('creator_type')->default('admin');
            $table->string('title');
            $table->decimal('cost')->default(0);
            $table->string('duration')->nullable();
            $table->string('delivery_zone')->nullable();
            $table->boolean('status')->default(1);
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_12_27_160000_create_app_promotion_customers_table.php'))->up();
    }
}
