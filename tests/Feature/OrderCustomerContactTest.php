<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Services\DeliveryAppStaffService;
use App\Services\OrderContactService;
use App\Services\OrderStatusUpdateService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Customer service logs what happened when reaching a customer; the result updates the order, shows on the list
 * and in the order timeline, and cancel reasons are counted in the stats.
 */
class OrderCustomerContactTest extends TestCase
{
    private const CONTACT_ENDPOINT = '/api/v2/delivery-man/staff/order-contact';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->boolean('is_active')->default(1);
            $table->boolean('is_online')->default(0);
            $table->string('app_role')->default('delivery_man');
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->string('order_source')->nullable();
            $table->decimal('order_amount', 24, 3)->default(0);
            $table->decimal('shipping_cost', 24, 3)->default(0);
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->date('scheduled_for')->nullable();
            $table->string('delivery_period', 50)->nullable();
            $table->string('cause')->nullable();
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('status');
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_10_29_002728_create_delivery_man_devices_table.php'))->up();
        (require base_path('database/migrations/2026_11_28_065306_create_order_activity_logs_table.php'))->up();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
    }

    public function test_no_answer_attempts_and_notes_show_on_the_list_and_in_the_admin_only_timeline(): void
    {
        $token = $this->createStaff(firstName: 'Mona');
        $orderId = DB::table('orders')->insertGetId([]);

        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'no_answer'], $this->authHeader($token))->assertOk();
        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'no_answer', 'note' => 'هيرد بعد المغرب'], $this->authHeader($token))->assertOk();

        $summary = app(OrderContactService::class)->getSummaries(orderIds: [$orderId])[$orderId];
        $this->assertSame('no_answer', $summary['last_result']);
        $this->assertSame(2, $summary['no_answer_count']);
        $this->assertSame('Mona Staff', $summary['last_by']);

        $timelineUri = '/api/v2/delivery-man/staff/order-activity?order_id='.$orderId;
        $this->getJson($timelineUri, $this->authHeader($token))->assertForbidden();
        $timeline = $this->getJson($timelineUri, $this->authHeader($this->createStaff(firstName: 'Admin', role: DeliveryManAppRole::Admin)))->assertOk()->json('activity');
        $this->assertSame(['customer_contact_note', 'customer_contact', 'customer_contact'], array_column($timeline, 'field'));
        $this->assertSame('هيرد بعد المغرب', $timeline[0]['new_value']);
        $this->assertSame(DeliveryManAppRole::CustomerService->value, $timeline[0]['actor_role']);
    }

    public function test_the_delivery_period_is_saved_with_the_confirmation_and_can_be_changed_later(): void
    {
        $orderId = DB::table('orders')->insertGetId(['order_status' => 'pending']);
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldReceive('updateStatus')
            ->andReturn(['status' => 1, 'message' => 'ok']));
        $headers = $this->authHeader($this->createStaff());
        $getPeriod = fn (): ?string => DB::table('orders')->where('id', $orderId)->value('delivery_period');

        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'confirmed', 'delivery_period' => 'أي وقت'], $headers)->assertOk();
        $this->assertSame('أي وقت', $getPeriod());

        $statusEndpoint = '/api/v2/delivery-man/staff/update-order-status';
        $this->putJson($statusEndpoint, ['order_id' => $orderId, 'status' => 'confirmed', 'delivery_period' => ' بعد العشا '], $headers)->assertOk();
        $this->assertSame('بعد العشا', $getPeriod());
        $this->putJson($statusEndpoint, ['order_id' => $orderId, 'status' => 'confirmed'], $headers)->assertOk();
        $this->putJson($statusEndpoint, ['order_id' => $orderId, 'status' => 'processing'], $headers)->assertOk();
        $this->assertSame('بعد العشا', $getPeriod());
        $this->putJson($statusEndpoint, ['order_id' => $orderId, 'status' => 'delivered', 'delivery_period' => 'قبل 2'], $headers)->assertOk();
        $this->assertSame('بعد العشا', $getPeriod());
        $this->putJson($statusEndpoint, ['order_id' => $orderId, 'status' => 'processing', 'delivery_period' => 'قبل 2'], $headers)->assertOk();
        $this->assertSame('قبل 2', $getPeriod());

        $periodEndpoint = '/api/v2/delivery-man/staff/update-delivery-period';
        $this->putJson($periodEndpoint, ['order_id' => $orderId, 'delivery_period' => str_repeat('و', 51)], $headers)->assertForbidden();
        $this->assertSame('قبل 2', $getPeriod());
        $this->putJson($periodEndpoint, ['order_id' => $orderId, 'delivery_period' => null], $headers)->assertOk();
        $this->assertNull($getPeriod());
    }

    public function test_the_delivery_period_is_not_saved_when_the_order_was_not_confirmed(): void
    {
        $orderId = DB::table('orders')->insertGetId(['order_status' => 'pending']);
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldReceive('updateStatus')
            ->andReturn(['status' => 0, 'message' => 'no']));

        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'confirmed', 'delivery_period' => 'قبل 2'], $this->authHeader($this->createStaff()))->assertOk();
        $this->assertNull(DB::table('orders')->where('id', $orderId)->value('delivery_period'));
    }

    public function test_confirmed_answer_confirms_a_pending_order(): void
    {
        $orderId = DB::table('orders')->insertGetId(['order_status' => 'pending']);
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldReceive('updateStatus')
            ->once()->withArgs(fn ($id, $status) => (int) $id === $orderId && $status === 'confirmed')
            ->andReturn(['status' => 1, 'message' => 'ok']));

        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'confirmed'], $this->authHeader($this->createStaff()))
            ->assertOk()->assertJson(['status' => 1]);
    }

    public function test_postponing_needs_a_day_and_sets_it(): void
    {
        $token = $this->createStaff();
        $orderId = DB::table('orders')->insertGetId([]);

        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'postponed'], $this->authHeader($token))->assertForbidden();
        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'postponed', 'scheduled_for' => '2026-12-20'], $this->authHeader($token))->assertOk();

        $this->assertStringStartsWith('2026-12-20', (string) DB::table('orders')->where('id', $orderId)->value('scheduled_for'));
    }

    public function test_canceling_needs_a_reason_saves_it_and_counts_it_in_the_stats(): void
    {
        $token = $this->createStaff();
        $orderId = DB::table('orders')->insertGetId(['updated_at' => '2026-12-14 10:00:00']);
        DB::table('orders')->insert(['order_status' => 'canceled', 'updated_at' => '2026-12-14 09:00:00']);
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldReceive('updateStatus')
            ->once()->andReturnUsing(function ($id, $status) {
                DB::table('orders')->where('id', $id)->update(['order_status' => $status, 'updated_at' => '2026-12-14 10:00:00']);

                return ['status' => 1, 'message' => 'ok'];
            }));

        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'cancel_requested'], $this->authHeader($token))->assertForbidden();
        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'cancel_requested', 'cancel_reason' => 'السعر أو مصاريف الشحن غالية'], $this->authHeader($token))->assertOk();

        $this->assertSame('السعر أو مصاريف الشحن غالية', DB::table('orders')->where('id', $orderId)->value('cause'));
        $stats = app(DeliveryAppStaffService::class)->getStats(dateFrom: Carbon::parse('2026-12-14'), dateTo: Carbon::parse('2026-12-14'));
        $this->assertEqualsCanonicalizing([
            ['reason' => 'السعر أو مصاريف الشحن غالية', 'count' => 1],
            ['reason' => null, 'count' => 1],
        ], $stats['cancel_reasons']);
    }

    public function test_a_failed_status_change_is_not_logged_as_a_contact(): void
    {
        $orderId = DB::table('orders')->insertGetId(['order_status' => 'pending']);
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldReceive('updateStatus')->andReturn(['status' => 0, 'message' => 'blocked']));

        $this->putJson(self::CONTACT_ENDPOINT, ['order_id' => $orderId, 'result' => 'confirmed'], $this->authHeader($this->createStaff()))
            ->assertJson(['status' => 0, 'message' => 'blocked']);

        $this->assertSame(0, DB::table('order_activity_logs')->count());
    }

    /**
     * @return array<string, string>
     */
    private function authHeader(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    private function createStaff(string $firstName = 'Omar', DeliveryManAppRole $role = DeliveryManAppRole::CustomerService): string
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => $firstName, 'l_name' => 'Staff', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return $token;
    }
}
