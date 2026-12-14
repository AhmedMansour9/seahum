<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Opening WhatsApp with the order confirmation in the delivery app posts who did it, for which order and when, to the staff Telegram group.
 */
class WhatsAppConfirmationTelegramTest extends TestCase
{
    private const ENDPOINT = '/api/v2/delivery-man/whatsapp-confirmation-sent';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        config([
            'services.telegram.bot_token' => '123456:test-token',
            'services.telegram.whatsapp_chat_id' => '-770627877',
            'order_regions.timezone' => 'Africa/Cairo',
        ]);
        $this->travelTo(now()->setTimezone('UTC')->setDate(2026, 12, 14)->setTime(13, 5));
    }

    public function test_customer_service_confirmation_reaches_the_telegram_group_with_order_sender_and_time(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $token = $this->createAccount(role: DeliveryManAppRole::CustomerService, firstName: 'Mona', lastName: 'Adel');
        $orderId = $this->createOrder(deliveryManId: null, externalOrderId: 'EO-55');

        $this->postJson(self::ENDPOINT, ['order_id' => $orderId], $this->authHeader($token))->assertOk();

        Http::assertSent(function (Request $request) use ($orderId) {
            return $request->url() === 'https://api.telegram.org/bot123456:test-token/sendMessage'
                && $request['chat_id'] === '-770627877'
                && $request['text'] === "✅ تأكيد واتساب\nطلب #{$orderId} (EO-55)\nبواسطة: Mona Adel — خدمة عملاء\nالعميل: Ahmed Mansour\nالوقت: 14/12 03:05 PM";
        });
    }

    public function test_delivery_man_can_report_only_his_own_orders(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $token = $this->createAccount(role: DeliveryManAppRole::DeliveryMan, accountId: $deliveryManId);
        $ownOrderId = $this->createOrder(deliveryManId: $deliveryManId);
        $otherOrderId = $this->createOrder(deliveryManId: $deliveryManId + 100);

        $this->postJson(self::ENDPOINT, ['order_id' => $otherOrderId], $this->authHeader($token))->assertNotFound();
        Http::assertNothingSent();

        $this->postJson(self::ENDPOINT, ['order_id' => $ownOrderId], $this->authHeader($token))->assertOk();
        Http::assertSent(fn (Request $request) => str_contains($request['text'], 'بواسطة: Omar Hassan — مندوب'));
    }

    public function test_without_telegram_settings_the_app_still_gets_success_and_nothing_is_posted(): void
    {
        Http::fake();
        config(['services.telegram.bot_token' => null]);
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);

        $this->postJson(self::ENDPOINT, ['order_id' => $this->createOrder(deliveryManId: null)], $this->authHeader($token))->assertOk();

        Http::assertNothingSent();
    }

    public function test_a_telegram_failure_never_logs_the_bot_token(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 400)]);
        Log::spy();
        $token = $this->createAccount(role: DeliveryManAppRole::Admin);

        $this->postJson(self::ENDPOINT, ['order_id' => $this->createOrder(deliveryManId: null)], $this->authHeader($token))->assertOk();

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'test-token'))->once();
    }

    /**
     * @return array<string, string>
     */
    private function authHeader(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    private function createAccount(DeliveryManAppRole $role, ?int &$accountId = null, string $firstName = 'Omar', string $lastName = 'Hassan'): string
    {
        $accountId = DB::table('delivery_men')->insertGetId([
            'f_name' => $firstName,
            'l_name' => $lastName,
            'phone' => '500000001',
            'is_active' => 1,
            'app_role' => $role->value,
        ]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return $token;
    }

    private function createOrder(?int $deliveryManId, ?string $externalOrderId = null): int
    {
        return DB::table('orders')->insertGetId([
            'delivery_man_id' => $deliveryManId,
            'external_order_id' => $externalOrderId,
            'shipping_address_data' => json_encode(['contact_person_name' => 'Ahmed Mansour']),
        ]);
    }

    private function createTables(): void
    {
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->string('phone')->nullable();
            $table->boolean('is_active')->default(1);
            $table->string('app_role')->default('delivery_man');
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status')->default('pending');
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->string('external_order_id')->nullable();
            $table->text('shipping_address_data')->nullable();
            $table->timestamps();
        });

        (require base_path('database/migrations/2026_10_29_002728_create_delivery_man_devices_table.php'))->up();
        (require base_path('database/migrations/2026_11_28_065306_create_order_activity_logs_table.php'))->up();
    }
}
