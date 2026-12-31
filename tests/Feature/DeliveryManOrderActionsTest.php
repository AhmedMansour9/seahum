<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Enums\OrderSource;
use App\Events\OrderStatusEvent;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\Order;
use App\Services\OrderContactService;
use App\Services\OrderStatusUpdateService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A delivery man postpones, cancels or writes a note on the orders assigned to him, from the delivery app.
 */
class DeliveryManOrderActionsTest extends TestCase
{
    private const ENDPOINT = '/api/v2/delivery-man/';

    private int $deliveryManId;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        config(['order_contact.delivery_man.actions' => ['postpone', 'note', 'cancel']]);
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        Event::fake([OrderStatusEvent::class]);
        Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00', 'Africa/Cairo'));
        [$this->deliveryManId, $this->token] = $this->createAccount();
    }

    public function test_postponing_an_easy_orders_order_on_its_way_sends_it_back_to_confirmed_without_telling_the_customer(): void
    {
        $orderId = $this->createOrder(['order_source' => OrderSource::EasyOrders->value, 'is_pause' => 1, 'customer_id' => 9]);

        $this->send('PUT', 'postpone-order', ['order_id' => $orderId, 'scheduled_for' => '2026-12-24', 'reason' => 'مش في البيت'])
            ->assertOk()->assertJsonPath('status', 1);

        $order = Order::findOrFail($orderId);
        $this->assertSame('confirmed', $order->order_status);
        $this->assertSame('2026-12-24', $order->scheduled_for->toDateString());
        $this->assertSame($this->deliveryManId, (int)$order->delivery_man_id);
        $this->assertFalse((bool)$order->is_pause);
        $this->assertTrue(Order::postponed()->whereKey($orderId)->exists());
        Event::assertNotDispatched(OrderStatusEvent::class);

        $reason = collect(app(OrderContactService::class)->getTimeline(orderId: $orderId))->firstWhere('field', OrderContactService::CONTACT_NOTE_FIELD);
        $this->assertSame(['مش في البيت', 'Mahmoud Ali'], [$reason['new_value'], $reason['actor_name']]);
    }

    public function test_postponing_a_store_order_on_its_way_uses_the_store_status_flow(): void
    {
        $orderId = $this->createOrder();
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldReceive('updateStatus')
            ->once()->with($orderId, 'confirmed', $this->deliveryManId, 'delivery_man', false)
            ->andReturnUsing(function () {
                app()->setLocale('en');

                return ['status' => 1, 'message' => 'ok'];
            }));

        $this->send('PUT', 'postpone-order', ['order_id' => $orderId, 'scheduled_for' => '2026-12-25', 'reason' => 'طلب ميعاد تاني'], ['lang' => 'eg'])
            ->assertOk()->assertJsonPath('message', 'الأوردر اتأجل');

        $this->assertStringStartsWith('2026-12-25', DB::table('orders')->where('id', $orderId)->value('scheduled_for'));
    }

    public function test_postponing_an_order_that_did_not_leave_yet_keeps_its_status(): void
    {
        $orderId = $this->createOrder(['order_status' => 'processing']);

        $this->send('PUT', 'postpone-order', ['order_id' => $orderId, 'scheduled_for' => '2026-12-24', 'reason' => 'مردش عليا'])->assertOk();

        $this->assertSame('processing', DB::table('orders')->where('id', $orderId)->value('order_status'));
    }

    public function test_a_blocked_status_change_postpones_nothing(): void
    {
        $orderId = $this->createOrder();
        $this->mock(OrderStatusUpdateService::class, fn (MockInterface $mock) => $mock->shouldReceive('updateStatus')->andReturn(['status' => 0, 'message' => 'blocked']));

        $this->send('PUT', 'postpone-order', ['order_id' => $orderId, 'scheduled_for' => '2026-12-24', 'reason' => 'مردش عليا'])
            ->assertJson(['status' => 0, 'message' => 'blocked']);

        $this->assertNull(DB::table('orders')->where('id', $orderId)->value('scheduled_for'));
        $this->assertSame(0, DB::table('order_activity_logs')->count());
    }

    public function test_canceling_takes_effect_at_once_and_keeps_the_reason_and_details(): void
    {
        $orderId = $this->createOrder(['order_source' => OrderSource::EasyOrders->value]);

        $this->send('PUT', 'cancel-order', ['order_id' => $orderId, 'reason' => 'رفض الاستلام مع المندوب', 'details' => 'قال السعر عالي'])
            ->assertOk()->assertJsonPath('status', 1);

        $order = Order::findOrFail($orderId);
        $this->assertSame(['canceled', 'رفض الاستلام مع المندوب'], [$order->order_status, $order->cause]);
        $this->assertDatabaseHas('order_status_histories', ['order_id' => $orderId, 'status' => 'canceled', 'user_type' => 'delivery_man', 'user_id' => $this->deliveryManId]);
        $this->assertDatabaseHas('order_activity_logs', ['order_id' => $orderId, 'field' => 'customer_contact_note', 'new_value' => 'قال السعر عالي', 'actor_name' => 'Mahmoud Ali']);
    }

    public function test_a_note_is_kept_with_who_wrote_it_and_leaves_the_order_as_it_is(): void
    {
        $orderId = $this->createOrder();

        $this->send('POST', 'order-note', ['order_id' => $orderId, 'note' => 'الأسانسير عطلان'])->assertOk();
        $this->send('POST', 'order-note', ['order_id' => $orderId, 'note' => 'سيبه مع البواب'])->assertOk();

        $notes = app(OrderContactService::class)->getDeliveryManNotes(orderId: $orderId);
        $this->assertSame(['سيبه مع البواب', 'الأسانسير عطلان'], array_column($notes, 'note'));
        $this->assertSame('Mahmoud Ali', $notes[0]['by']);
        $this->assertNotEmpty($notes[0]['at']);
        $this->assertSame('out_for_delivery', DB::table('orders')->where('id', $orderId)->value('order_status'));
    }

    /**
     * @param array<string, string> $data
     */
    #[DataProvider('incompleteRequests')]
    public function test_a_day_after_today_a_reason_and_a_note_are_required(string $method, string $action, array $data): void
    {
        $orderId = $this->createOrder();

        $this->send($method, $action, ['order_id' => $orderId] + $data)->assertForbidden()->assertJsonStructure(['errors']);

        $this->assertSame('out_for_delivery', DB::table('orders')->where('id', $orderId)->value('order_status'));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, string>}>
     */
    public static function incompleteRequests(): array
    {
        return [
            'postpone without a day' => ['PUT', 'postpone-order', ['reason' => 'مردش عليا']],
            'postpone to today' => ['PUT', 'postpone-order', ['scheduled_for' => '2026-12-23', 'reason' => 'مردش عليا']],
            'postpone too far' => ['PUT', 'postpone-order', ['scheduled_for' => '2027-12-23', 'reason' => 'مردش عليا']],
            'postpone without a reason' => ['PUT', 'postpone-order', ['scheduled_for' => '2026-12-24']],
            'cancel without a reason' => ['PUT', 'cancel-order', []],
            'empty note' => ['POST', 'order-note', ['note' => '  ']],
        ];
    }

    public function test_a_delivery_man_only_writes_notes_while_postponing_and_canceling_are_left_to_the_office(): void
    {
        $this->assertSame(['note'], (require config_path('order_contact.php'))['delivery_man']['actions']);
        config(['order_contact.delivery_man.actions' => ['note']]);
        $orderId = $this->createOrder();
        $message = 'التأجيل والإلغاء من الإدارة بس. اكتب ملاحظة على الأوردر وكلّم الإدارة';
        $refusedRequests = [
            'postpone-order' => ['scheduled_for' => '2026-12-24', 'reason' => 'مش في البيت'],
            'cancel-order' => ['reason' => 'العميل غيّر رأيه'],
            'update-order-status' => ['status' => 'canceled'],
            'update-expected-delivery' => ['expected_delivery_date' => '2026-12-24'],
        ];

        foreach ($refusedRequests as $action => $data) {
            $this->send('PUT', $action, ['order_id' => $orderId] + $data, ['lang' => 'eg'])->assertForbidden()->assertJsonPath('errors.0.message', $message);
        }
        $this->send('POST', 'order-note', ['order_id' => $orderId, 'note' => 'عايزه بكرة'])->assertOk();

        $order = Order::findOrFail($orderId);
        $this->assertSame(['out_for_delivery', null], [$order->order_status, $order->scheduled_for]);
    }

    public function test_another_delivery_mans_order_cannot_be_touched(): void
    {
        [$otherDeliveryManId] = $this->createAccount();
        $orderId = $this->createOrder(['delivery_man_id' => $otherDeliveryManId]);

        foreach ($this->validRequests($orderId) as [$method, $action, $data]) {
            $this->send($method, $action, $data)->assertNotFound();
        }

        $this->assertSame(0, DB::table('order_activity_logs')->count());
    }

    #[DataProvider('finishedStatuses')]
    public function test_a_finished_order_cannot_be_touched(string $status): void
    {
        $orderId = $this->createOrder(['order_status' => $status]);

        foreach ($this->validRequests($orderId) as [$method, $action, $data]) {
            $this->send($method, $action, $data)->assertForbidden();
        }

        $this->assertSame($status, DB::table('orders')->where('id', $orderId)->value('order_status'));
        $this->assertSame(0, DB::table('order_activity_logs')->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function finishedStatuses(): array
    {
        return ['delivered' => ['delivered'], 'canceled' => ['canceled'], 'returned' => ['returned'], 'failed' => ['failed']];
    }

    public function test_staff_accounts_do_not_use_the_delivery_man_buttons(): void
    {
        [$staffId, $this->token] = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $orderId = $this->createOrder(['delivery_man_id' => $staffId]);

        $this->send('PUT', 'cancel-order', ['order_id' => $orderId, 'reason' => 'العميل غيّر رأيه'])->assertForbidden();

        $this->assertSame('out_for_delivery', DB::table('orders')->where('id', $orderId)->value('order_status'));
    }

    public function test_the_admin_order_page_block_shows_what_was_written_from_the_delivery_app(): void
    {
        $orderId = $this->createOrder(['order_source' => OrderSource::EasyOrders->value]);
        $this->send('POST', 'order-note', ['order_id' => $orderId, 'note' => '<b>الأسانسير</b> عطلان']);
        $this->send('PUT', 'cancel-order', ['order_id' => $orderId, 'reason' => 'العميل غيّر رأيه']);

        $this->view('admin-views.order.partials._delivery-app-notes', ['order' => Order::findOrFail($orderId)])
            ->assertSee('<b>الأسانسير</b> عطلان')
            ->assertSee('العميل غيّر رأيه')
            ->assertSee('Mahmoud Ali');
        $this->view('admin-views.order.partials._delivery-app-notes', ['order' => Order::findOrFail($this->createOrder())])
            ->assertDontSee('delivery-app-notes');
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function validRequests(int $orderId): array
    {
        return [
            ['PUT', 'postpone-order', ['order_id' => $orderId, 'scheduled_for' => '2026-12-24', 'reason' => 'مش في البيت']],
            ['PUT', 'cancel-order', ['order_id' => $orderId, 'reason' => 'العميل غيّر رأيه']],
            ['POST', 'order-note', ['order_id' => $orderId, 'note' => 'سيبه مع البواب']],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function send(string $method, string $action, array $data, array $headers = []): TestResponse
    {
        return $this->json($method, self::ENDPOINT . $action, $data, ['Authorization' => 'Bearer ' . $this->token, ...$headers]);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function createAccount(DeliveryManAppRole $role = DeliveryManAppRole::DeliveryMan): array
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Mahmoud', 'l_name' => 'Ali', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return [$accountId, $token];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createOrder(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId($attributes + ['order_status' => 'out_for_delivery', 'delivery_man_id' => $this->deliveryManId, 'order_source' => OrderSource::App->value]);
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
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->string('delivery_type')->nullable();
            $table->date('scheduled_for')->nullable();
            $table->boolean('is_pause')->default(0);
            $table->string('cause')->nullable();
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
        (require base_path('database/migrations/2026_10_29_002728_create_delivery_man_devices_table.php'))->up();
        (require base_path('database/migrations/2026_11_28_065306_create_order_activity_logs_table.php'))->up();
    }
}
