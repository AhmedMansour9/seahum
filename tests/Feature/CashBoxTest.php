<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\CashMovement;
use App\Models\DeliveryMan;
use App\Services\StaffNotificationService;
use ArrayObject;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The cash box of the delivery app: balances, the daily cash of the delivery men and the counts.
 */
class CashBoxTest extends TestCase
{
    private const URL = '/api/v2/delivery-man/staff/finance/';

    private const TODAY = '2026-12-30';

    private const YESTERDAY = '2026-12-29';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->travelTo(self::TODAY . ' 20:00:00');
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->string('app_role')->default('delivery_man');
            $table->boolean('is_active')->default(1);
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status')->default('delivered');
            $table->string('payment_status')->default('unpaid');
            $table->string('payment_method')->nullable();
            $table->string('order_source')->nullable();
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->decimal('order_amount', 12, 2)->default(0);
            $table->decimal('shipping_cost', 12, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('status');
            $table->timestamps();
        });
        foreach (['2026_10_29_002728_create_delivery_man_devices_table', '2026_12_29_110000_create_expenses_tables', '2026_12_30_120000_create_cash_movements_table', '2026_12_30_180000_create_suppliers_tables', '2026_12_30_210000_add_custody_and_expense_receipts'] as $migration) {
            (require base_path("database/migrations/$migration.php"))->up();
        }
    }

    public function test_each_place_has_its_balance_and_expenses_leave_the_place_they_were_paid_from(): void
    {
        $this->addMovement('deposit', 'cash', 5000);
        $this->addMovement('withdrawal', 'cash', 1200.5);
        $this->sendAs('POST', 'cash-box/transfers', ['from' => 'cash', 'to' => 'bank', 'amount' => 1000, 'moved_on' => self::TODAY])->assertOk();
        $this->addExpense(['amount' => 300, 'paid_from' => 'cash', 'note' => 'Bags']);
        $this->addExpense(['amount' => 9999]);

        $cashBox = $this->getCashBox();

        $this->assertEquals([['place' => 'cash', 'amount' => 2499.5], ['place' => 'bank', 'amount' => 1000], ['place' => 'instapay', 'amount' => 0]], $cashBox['balances']);
        $this->assertEquals(3499.5, $cashBox['total']);
        $this->assertCount(5, $cashBox['movements']);
        $expense = collect($cashBox['movements'])->firstWhere('kind', 'expense');
        $this->assertEquals([-300, 'cash', 'Bags', 'rent'], [$expense['amount'], $expense['place'], $expense['note'], $expense['category']]);
    }

    public function test_deleting_one_side_of_a_transfer_deletes_both(): void
    {
        $this->addMovement('deposit', 'cash', 500);
        $this->sendAs('POST', 'cash-box/transfers', ['from' => 'cash', 'to' => 'instapay', 'amount' => 200, 'moved_on' => self::TODAY])->assertOk();

        $this->sendAs('DELETE', 'cash-box/movements/' . CashMovement::where('place', 'instapay')->sole()->id)->assertOk();

        $this->assertEquals([500, 0, 0], array_column($this->getCashBox()['balances'], 'amount'));
        $this->assertSame(3, CashMovement::withTrashed()->count());
    }

    public function test_a_count_keeps_the_difference_and_the_balance_becomes_what_was_counted(): void
    {
        $this->addMovement('deposit', 'cash', 1000);

        $this->sendAs('POST', 'cash-box/counts', ['place' => 'cash', 'counted_amount' => 940])->assertOk()->assertJsonPath('difference', -60);
        $this->sendAs('POST', 'cash-box/counts', ['place' => 'cash', 'counted_amount' => 940])->assertOk()->assertJsonPath('difference', 0);

        $this->assertEquals(940, $this->getCashBox()['total']);
    }

    public function test_a_delivery_man_owes_the_cash_of_the_orders_delivered_that_day_with_easy_orders_shipping(): void
    {
        $karim = $this->createDeliveryMan('Karim');
        $this->createDeliveredOrder($karim, ['order_amount' => 1000.02, 'shipping_cost' => 75, 'order_source' => 'easy_orders']);
        $this->createDeliveredOrder($karim, ['order_amount' => 400, 'shipping_cost' => 75, 'order_source' => 'app', 'payment_method' => 'cash_on_delivery']);
        $this->createDeliveredOrder($karim, ['order_amount' => 700, 'payment_status' => 'paid', 'payment_method' => 'cash_on_delivery']);
        $this->createDeliveredOrder($karim, ['order_amount' => 50, 'payment_method' => 'offline_payment']);
        $this->createDeliveredOrder($karim, ['order_amount' => 900, 'order_status' => 'returned']);
        $this->createDeliveredOrder(null, ['order_amount' => 60]);

        $handovers = $this->getHandovers();

        $this->assertEquals([['id' => $karim, 'name' => 'Karim', 'orders_count' => 2, 'due' => 1475, 'received' => 0, 'remaining' => 1475, 'previous_remaining' => 0]], $handovers['delivery_men']);
        $this->assertEquals([60, 750], [$handovers['without_delivery_man'], $handovers['paid_online']]);
    }

    public function test_the_cash_is_received_in_parts_and_never_more_than_what_is_left(): void
    {
        $karim = $this->createDeliveryMan('Karim');
        $this->createDeliveredOrder($karim, ['order_amount' => 1000]);

        $this->receive($karim, 600, place: 'cash')->assertOk();
        $this->receive($karim, 400.5)->assertForbidden();
        $this->receive($karim, 400, place: 'instapay')->assertOk();
        $this->receive($karim, 400, place: 'instapay')->assertForbidden();

        $this->assertEquals([1000, 1000, 0], [$this->getHandovers()['delivery_men'][0]['due'], $this->getHandovers()['delivery_men'][0]['received'], $this->getHandovers()['delivery_men'][0]['remaining']]);
        $cashBox = $this->getCashBox();
        $this->assertEquals([600, 0, 400], array_column($cashBox['balances'], 'amount'));
        $this->assertSame(['Karim', self::TODAY], [$cashBox['movements'][0]['person'], $cashBox['movements'][0]['collected_for']]);
    }

    public function test_cash_left_from_earlier_days_shows_from_the_first_day_of_the_cash_box(): void
    {
        $karim = $this->createDeliveryMan('Karim');
        $this->createDeliveredOrder($karim, ['order_amount' => 5000], day: '2026-12-27');
        $this->createDeliveredOrder($karim, ['order_amount' => 800], day: self::YESTERDAY);
        $this->assertSame([], $this->getHandovers()['delivery_men']);

        $this->receive($karim, 500, day: self::YESTERDAY)->assertOk();

        $this->assertEquals([0, 300], [$this->getHandovers()['delivery_men'][0]['due'], $this->getHandovers()['delivery_men'][0]['previous_remaining']]);
        $this->receive($karim, 300, day: self::YESTERDAY)->assertOk();
        $this->assertSame([], $this->getHandovers()['delivery_men']);
    }

    public function test_the_admins_are_asked_every_hour_of_the_evening_until_the_cash_is_received(): void
    {
        $pushes = $this->recordPushes();
        $admin = DB::table('delivery_men')->insertGetId(['f_name' => 'Admin', 'app_role' => 'admin']);
        DB::table('delivery_men')->insert(['f_name' => 'Service', 'app_role' => 'customer_service']);
        [$karim, $bilal] = [$this->createDeliveryMan('Karim'), $this->createDeliveryMan('Bilal')];
        $this->createDeliveredOrder($karim, ['order_amount' => 1000]);
        $this->createDeliveredOrder($bilal, ['order_amount' => 500]);

        $this->travelTo(Carbon::parse('2026-12-30 20:00:00', 'Africa/Cairo'));
        $this->artisan('finance:remind-courier-cash')->assertSuccessful();
        $this->assertSame([$admin], array_column($pushes->getArrayCopy(), 'account_id'));
        $this->assertSame('💵 استلمت 1,500 ج.م من 2 مناديب ولا لسه؟', $pushes[0]['title']);
        $this->assertStringContainsString("Karim: 1,000 ج.م\nBilal: 500 ج.م", $pushes[0]['description']);
        $this->assertSame(['staff_cash_reminder', 'seahum_delivery'], [$pushes[0]['type'], $pushes[0]['android_channel_id']]);

        DB::table('cash_movements')->insert(['kind' => 'handover', 'place' => 'cash', 'amount' => 500, 'moved_on' => self::TODAY, 'collected_for' => self::TODAY, 'delivery_man_id' => $bilal]);
        $this->travelTo(Carbon::parse('2026-12-30 22:00:00', 'Africa/Cairo'));
        $this->artisan('finance:remind-courier-cash');
        $this->assertSame('⏰ الساعة 10 ولسه 1,000 ج.م مع Karim', $pushes[1]['title']);

        $this->travelTo(Carbon::parse('2026-12-31 00:00:00', 'Africa/Cairo'));
        $this->artisan('finance:remind-courier-cash');
        $this->assertSame('🚨 آخر تذكير: 1,000 ج.م لسه مع Karim', $pushes[2]['title']);

        DB::table('cash_movements')->insert(['kind' => 'handover', 'place' => 'cash', 'amount' => 1000, 'moved_on' => self::TODAY, 'collected_for' => self::TODAY, 'delivery_man_id' => $karim]);
        $this->artisan('finance:remind-courier-cash');
        $this->assertCount(3, $pushes);
    }

    public function test_reminders_stop_for_a_delivery_man_who_is_not_expected_to_pay_that_day_only(): void
    {
        $pushes = $this->recordPushes();
        $company = $this->createDeliveryMan('Shipping company');
        $this->createDeliveredOrder($company, ['order_amount' => 1000]);
        $this->sendAs('GET', 'cash-box/reminder')->assertJsonPath('day', self::TODAY)->assertJsonPath('delivery_men.0.id', $company);

        $this->sendAs('POST', 'cash-box/reminder/stop', ['delivery_man_id' => $company, 'day' => self::TODAY])->assertOk();

        $this->sendAs('GET', 'cash-box/reminder')->assertJsonPath('delivery_men', []);
        $this->artisan('finance:remind-courier-cash');
        $this->assertCount(0, $pushes);
        $this->assertEquals(1000, $this->getHandovers()['delivery_men'][0]['remaining']);

        $this->createDeliveredOrder($company, ['order_amount' => 200], day: '2026-12-31');
        $this->travelTo(Carbon::parse('2026-12-31 20:00:00', 'Africa/Cairo'));
        $this->sendAs('GET', 'cash-box/reminder')->assertJsonPath('delivery_men.0.remaining', 200);
    }

    public function test_the_reminder_runs_from_8_to_midnight_in_cairo(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $event = collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains($event->command, 'finance:remind-courier-cash'));

        $this->assertSame(['0 0,20-23 * * *', 'Africa/Cairo'], [$event->expression, $event->timezone]);
    }

    public function test_online_payments_come_in_by_themselves_once_and_follow_their_orders(): void
    {
        $this->createDeliveredOrder(null, ['order_amount' => 9000, 'payment_status' => 'paid'], day: self::YESTERDAY);
        $paid = $this->createDeliveredOrder(null, ['order_amount' => 1000.02, 'shipping_cost' => 75, 'order_source' => 'easy_orders', 'payment_status' => 'paid', 'payment_method' => 'cash_on_delivery']);
        $unconfirmed = $this->createDeliveredOrder(null, ['order_amount' => 500, 'payment_method' => 'offline_payment']);
        $this->createDeliveredOrder(null, ['order_amount' => 300, 'payment_method' => 'cash_on_delivery']);

        $this->getCashBox();
        $cashBox = $this->getCashBox();
        $this->assertEquals([0, 0, 1575], array_column($cashBox['balances'], 'amount'));
        $this->assertEquals([[$unconfirmed, true, 500], [$paid, false, 1075]], array_map(fn (array $movement): array => [$movement['order_id'], $movement['is_unconfirmed'], $movement['amount']], $cashBox['movements']));

        DB::table('orders')->where('id', $paid)->update(['order_amount' => 1200]);
        DB::table('orders')->where('id', $unconfirmed)->update(['order_status' => 'returned']);
        $this->assertEquals(1275, $this->getCashBox()['total']);

        DB::table('orders')->where('id', $unconfirmed)->update(['order_status' => 'delivered']);
        $this->assertEquals(1775, $this->getCashBox()['total']);
    }

    public function test_an_online_payment_that_never_arrived_stays_deleted(): void
    {
        $this->createDeliveredOrder(null, ['order_amount' => 500, 'payment_method' => 'offline_payment']);
        $this->sendAs('DELETE', 'cash-box/movements/' . $this->getCashBox()['movements'][0]['id'])->assertOk();

        $this->assertEquals(0, $this->getCashBox()['total']);
    }

    public function test_a_count_includes_the_online_payments_nobody_saw_yet(): void
    {
        $this->createDeliveredOrder(null, ['order_amount' => 500, 'payment_status' => 'paid']);

        $this->sendAs('POST', 'cash-box/counts', ['place' => 'instapay', 'counted_amount' => 450])->assertJsonPath('difference', -50);

        $this->assertEquals(450, $this->getCashBox()['total']);
    }

    #[TestWith([['kind' => 'handover']])]
    #[TestWith([['place' => 'pocket']])]
    #[TestWith([['amount' => -5]])]
    #[TestWith([['moved_on' => '2026-12-31']])]
    public function test_invalid_movements_are_rejected(array $change): void
    {
        $this->sendAs('POST', 'cash-box/movements', ['kind' => 'deposit', 'place' => 'cash', 'amount' => 5, 'moved_on' => self::TODAY, ...$change])->assertForbidden();
        $this->sendAs('POST', 'cash-box/transfers', ['from' => 'cash', 'to' => 'cash', 'amount' => 5, 'moved_on' => self::TODAY])->assertForbidden();
        $this->assertSame(0, CashMovement::count());
    }

    #[TestWith([DeliveryManAppRole::DeliveryMan])]
    #[TestWith([DeliveryManAppRole::CustomerService])]
    #[TestWith([DeliveryManAppRole::WarehouseSupervisor])]
    public function test_the_cash_box_is_closed_to_other_accounts(DeliveryManAppRole $role): void
    {
        $period = '?date_from=' . self::TODAY . '&date_to=' . self::TODAY;
        foreach ([['GET', "cash-box$period"], ['GET', 'cash-box/handovers?day=' . self::TODAY], ['GET', 'cash-box/reminder'], ['POST', 'cash-box/reminder/stop'], ['POST', 'cash-box/handovers'], ['POST', 'cash-box/movements'], ['POST', 'cash-box/transfers'], ['POST', 'cash-box/counts'], ['DELETE', 'cash-box/movements/1']] as [$method, $path]) {
            $this->sendAs($method, $path, role: $role)->assertForbidden()->assertJsonMissingPath('balances');
        }
    }

    private function recordPushes(): ArrayObject
    {
        $pushes = new ArrayObject();
        $service = Mockery::mock(StaffNotificationService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('sendPushNotificationToDeliveryManDevices')
            ->andReturnUsing(function (DeliveryMan $deliveryMan, array $data) use ($pushes): void {
                $pushes[] = ['account_id' => $deliveryMan->id] + $data;
            });
        $this->app->instance(StaffNotificationService::class, $service);

        return $pushes;
    }

    private function createDeliveryMan(string $name): int
    {
        return DB::table('delivery_men')->insertGetId(['f_name' => $name]);
    }

    private function createDeliveredOrder(?int $deliveryManId, array $data, string $day = self::TODAY): int
    {
        $orderId = DB::table('orders')->insertGetId(['delivery_man_id' => $deliveryManId, 'updated_at' => self::TODAY . ' 19:00:00', ...$data]);
        DB::table('order_status_histories')->insert(['order_id' => $orderId, 'status' => 'delivered', 'created_at' => "$day 15:00:00"]);

        return $orderId;
    }

    private function addMovement(string $kind, string $place, float $amount): void
    {
        $this->sendAs('POST', 'cash-box/movements', ['kind' => $kind, 'place' => $place, 'amount' => $amount, 'moved_on' => self::TODAY])->assertOk();
    }

    private function addExpense(array $data): void
    {
        $this->sendAs('POST', 'expenses', ['category' => 'rent', 'spent_on' => self::TODAY, ...$data])->assertOk();
    }

    private function receive(int $deliveryManId, float $amount, string $day = self::TODAY, string $place = 'cash'): TestResponse
    {
        return $this->sendAs('POST', 'cash-box/handovers', ['delivery_man_id' => $deliveryManId, 'day' => $day, 'amount' => $amount, 'place' => $place]);
    }

    private function getCashBox(): array
    {
        return $this->sendAs('GET', 'cash-box?date_from=' . self::TODAY . '&date_to=' . self::TODAY)->assertOk()->json();
    }

    private function getHandovers(): array
    {
        return $this->sendAs('GET', 'cash-box/handovers?day=' . self::TODAY)->assertOk()->json();
    }

    private function sendAs(string $method, string $path, array $data = [], DeliveryManAppRole $role = DeliveryManAppRole::Admin): TestResponse
    {
        $accountId = DB::table('delivery_men')->insertGetId(['f_name' => 'Staff', 'app_role' => $role->value]);
        $token = Str::random(50);
        DB::table('delivery_man_devices')->insert(['delivery_man_id' => $accountId, 'auth_token' => $token]);

        return $this->json($method, self::URL . $path, $data, ['Authorization' => 'Bearer ' . $token]);
    }
}
