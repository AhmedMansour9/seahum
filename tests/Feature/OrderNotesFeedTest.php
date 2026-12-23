<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Services\OrderContactService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Notes written on orders, gathered from the order itself and its activity log into one list.
 */
class OrderNotesFeedTest extends TestCase
{
    private int $minute = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->withoutMiddleware(ActivationCheckMiddleware::class);
    }

    public function test_the_admin_app_sees_every_kind_of_note_newest_first_with_its_order(): void
    {
        [$courierId] = $this->createAccount(DeliveryManAppRole::DeliveryMan);
        [, $adminToken] = $this->createAccount(DeliveryManAppRole::Admin);
        $orderId = $this->createOrder(['order_note' => ' متنضف ومتقطع ', 'delivery_man_id' => $courierId]);
        $this->log($orderId, OrderContactService::DELIVERY_MAN_NOTE_FIELD, 'مش لاقي العمارة');
        $this->log($orderId, OrderContactService::CONTACT_FIELD, 'called');
        $this->log($orderId, OrderContactService::CONTACT_NOTE_FIELD, 'كلموه بعد المغرب');
        $this->log($orderId, OrderContactService::CONTACT_FIELD, 'postponed');
        $this->log($orderId, OrderContactService::CONTACT_NOTE_FIELD, 'مش في البيت');
        $this->log($orderId, 'order_status', 'confirmed');
        $this->log($orderId, 'cause', null);

        $response = $this->getNotes($adminToken)->assertOk()
            ->assertJsonPath('total_size', 4)
            ->assertJsonPath('type_counts', ['customer' => 1, 'delivery_man' => 1, 'staff' => 1, 'change' => 1]);

        $this->assertSame([
            ['change', 'postponed', 'مش في البيت'],
            ['staff', null, 'كلموه بعد المغرب'],
            ['delivery_man', null, 'مش لاقي العمارة'],
            ['customer', null, 'متنضف ومتقطع'],
        ], array_map(fn (array $note): array => [$note['type'], $note['change'], $note['note']], $response->json('notes')));
        $response->assertJsonPath('notes.2.by', 'Writer')
            ->assertJsonPath('notes.3.by', 'منى عادل')
            ->assertJsonPath('notes.3.order_id', $orderId)
            ->assertJsonPath('notes.3.order_status', 'processing')
            ->assertJsonPath('notes.3.delivery_man_name', 'Mahmoud Ali');
    }

    public function test_a_cancel_reason_is_told_apart_from_an_undecided_one(): void
    {
        [, $token] = $this->createAccount(DeliveryManAppRole::CustomerService);
        $canceledOrderId = $this->createOrder(['order_status' => 'canceled']);
        $this->log($canceledOrderId, OrderContactService::CONTACT_FIELD, 'postponed');
        $this->log($canceledOrderId, 'cause', 'العميل غيّر رأيه');
        $openOrderId = $this->createOrder();
        $this->log($openOrderId, OrderContactService::CONTACT_FIELD, 'postponed');
        $this->log($openOrderId, 'cause', 'بكرة');

        $this->getNotes($token)->assertOk()
            ->assertJsonPath('notes.0.change', null)
            ->assertJsonPath('notes.1.change', 'canceled');
    }

    public function test_a_delivery_man_sees_only_the_notes_of_his_own_orders(): void
    {
        [$courierId, $token] = $this->createAccount(DeliveryManAppRole::DeliveryMan);
        [$otherCourierId] = $this->createAccount(DeliveryManAppRole::DeliveryMan);
        $this->createOrder(['order_note' => 'بتاعي', 'delivery_man_id' => $courierId]);
        $otherOrderId = $this->createOrder(['order_note' => 'مش بتاعي', 'delivery_man_id' => $otherCourierId]);
        $this->createOrder(['order_note' => 'من غير مندوب']);
        $this->log($otherOrderId, OrderContactService::DELIVERY_MAN_NOTE_FIELD, 'مش بتاعي');

        $response = $this->getNotes($token, ['search' => 'بتاعي'])->assertOk()->assertJsonPath('total_size', 1);
        $this->assertSame('بتاعي', $response->json('notes.0.note'));
        $this->getNotes($token)->assertJsonPath('total_size', 1);
        $this->getNotes($token, ['search' => (string)$otherOrderId, 'type' => 'delivery_man'])->assertJsonPath('total_size', 0);
    }

    public function test_a_delivery_man_sees_the_notes_of_his_orders_of_today_only(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 00:30', 'Africa/Cairo'));
        [$courierId, $token] = $this->createAccount(DeliveryManAppRole::DeliveryMan);
        $yesterday = Carbon::parse('2026-12-22 23:30', 'Africa/Cairo')->setTimezone(config('app.timezone'))->toDateTimeString();
        $today = now()->toDateTimeString();
        $orders = [
            'open since yesterday' => ['order_status' => 'out_for_delivery', 'updated_at' => $yesterday],
            'postponed to today' => ['order_status' => 'confirmed', 'updated_at' => $yesterday, 'scheduled_for' => '2026-12-23'],
            'delivered today' => ['order_status' => 'delivered', 'updated_at' => $today],
            'received today' => ['order_status' => 'canceled', 'updated_at' => $yesterday, 'deliveryman_assigned_at' => $today],
            'postponed to tomorrow' => ['order_status' => 'confirmed', 'updated_at' => $yesterday, 'scheduled_for' => '2026-12-24'],
            'delivered yesterday' => ['order_status' => 'delivered', 'updated_at' => $yesterday, 'deliveryman_assigned_at' => $yesterday],
        ];
        foreach ($orders as $note => $order) {
            $this->createOrder($order + ['order_note' => $note, 'delivery_man_id' => $courierId]);
        }

        $notes = array_column($this->getNotes($token)->assertOk()->json('notes'), 'note');

        $this->assertEqualsCanonicalizing(['open since yesterday', 'postponed to today', 'delivered today', 'received today'], $notes);
    }

    #[TestWith([DeliveryManAppRole::Admin, 3])]
    #[TestWith([DeliveryManAppRole::WarehouseSupervisor, 3])]
    #[TestWith([DeliveryManAppRole::CustomerService, 5])]
    public function test_the_admin_and_warehouse_supervisor_see_only_orders_being_prepared_or_on_their_way(DeliveryManAppRole $role, int $visibleNotes): void
    {
        [, $token] = $this->createAccount($role);
        foreach (['confirmed', 'processing', 'pending', 'out_for_delivery', 'delivered'] as $status) {
            $this->createOrder(['order_note' => $status, 'order_status' => $status]);
        }

        $response = $this->getNotes($token)->assertJsonPath('total_size', $visibleNotes)->assertJsonPath('type_counts.customer', $visibleNotes);
        $this->assertContains('confirmed', array_column($response->json('notes'), 'note'));
        $this->assertContains('processing', array_column($response->json('notes'), 'note'));
        $this->assertContains('out_for_delivery', array_column($response->json('notes'), 'note'));
    }

    public function test_notes_are_filtered_by_type_searched_and_paged(): void
    {
        [, $token] = $this->createAccount(DeliveryManAppRole::Admin);
        $firstOrderId = $this->createOrder(['order_note' => 'خصم 100%']);
        $secondOrderId = $this->createOrder(['order_note' => 'شرايح']);
        $this->log($secondOrderId, OrderContactService::DELIVERY_MAN_NOTE_FIELD, 'الدور التالت');
        $this->createOrder(['order_note' => '   ']);
        $this->createOrder(['order_note' => 'من الكاشير', 'order_type' => 'POS']);

        $this->getNotes($token)->assertJsonPath('total_size', 3);
        $this->getNotes($token, ['type' => 'customer'])->assertJsonPath('total_size', 2)->assertJsonPath('type_counts.delivery_man', 1);
        $this->getNotes($token, ['search' => '#'.$secondOrderId])->assertJsonPath('total_size', 2);
        $this->getNotes($token, ['search' => '0%'])->assertJsonPath('total_size', 1)->assertJsonPath('notes.0.order_id', $firstOrderId);
        $this->getNotes($token, ['limit' => 2, 'offset' => 2])->assertJsonCount(1, 'notes')->assertJsonPath('total_size', 3);
        $this->getNotes($token, ['type' => 'unknown'])->assertForbidden();
    }

    public function test_notes_need_a_signed_in_account(): void
    {
        $this->getNotes('wrong')->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function getNotes(string $token, array $query = []): TestResponse
    {
        return $this->getJson('/api/v2/delivery-man/order-notes?'.http_build_query($query), ['Authorization' => 'Bearer '.$token]);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function createAccount(DeliveryManAppRole $role): array
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Mahmoud', 'l_name' => 'Ali', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return [$accountId, $token];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createOrder(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId($attributes + [
            'order_status' => 'processing',
            'shipping_address_data' => json_encode(['contact_person_name' => 'منى عادل']),
            'created_at' => $this->nextMinute(),
        ]);
    }

    private function log(int $orderId, string $field, ?string $value): void
    {
        DB::table('order_activity_logs')->insert([
            'order_id' => $orderId, 'field' => $field, 'new_value' => $value, 'actor_type' => 'delivery_man',
            'actor_name' => 'Writer', 'source' => 'delivery_app', 'created_at' => $this->nextMinute(),
        ]);
    }

    private function nextMinute(): string
    {
        return now()->startOfDay()->addMinutes(++$this->minute)->toDateTimeString();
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
            $table->timestamp('deliveryman_assigned_at')->nullable();
            $table->boolean('is_pause')->default(0);
            $table->text('order_note')->nullable();
            $table->text('shipping_address_data')->nullable();
            $table->unsignedBigInteger('shipping_address')->nullable();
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
