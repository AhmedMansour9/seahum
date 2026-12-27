<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Enums\OrderSource;
use App\Models\DeliveryMan;
use App\Services\OrderContactService;
use App\Services\ScheduledOrderStatusService;
use App\Services\StaffNotificationService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Customer service is reminded of each waiting order when it is time to reach out to its customer.
 */
class OrderFollowUpRemindersTest extends TestCase
{
    private const COMMAND = 'orders:send-follow-up-reminders';

    private int $adminId;

    private int $customerServiceId;

    /** @var array<int, array{account_id: int, title: string, description: string, order_id: int}> */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        $this->travelToCairo('2026-12-28 13:00');
        $this->adminId = $this->createAccount(role: DeliveryManAppRole::Admin);
        $this->customerServiceId = $this->createAccount(role: DeliveryManAppRole::CustomerService);
        $this->createAccount(role: DeliveryManAppRole::DeliveryMan);

        $service = Mockery::mock(StaffNotificationService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('sendPushNotificationToDeliveryManDevices')
            ->andReturnUsing(function (DeliveryMan $deliveryMan, array $data) {
                $this->pushes[] = ['account_id' => $deliveryMan->id] + $data;
            });
        $this->app->instance(StaffNotificationService::class, $service);
    }

    public function test_a_new_order_is_reminded_of_until_its_customer_answers(): void
    {
        $orderId = $this->createOrder();

        $this->travel(119)->minutes();
        $this->assertReminded(null);
        $this->travel(1)->minutes();
        $this->assertReminded("📞 كلّم أحمد، أوردر #{$orderId}", 'لسه محدش كلمه، والأوردر من 2 س');
        $this->travel(5)->minutes();
        $this->assertReminded(null);

        $this->contact($orderId, 'no_answer');
        $this->travel(4)->hours();
        $this->assertReminded("📞 كلّم أحمد تاني، أوردر #{$orderId}", 'مردش مرة، آخر محاولة من 4 س');

        $this->travel(1)->minutes();
        $this->contact($orderId, 'no_answer');
        $this->travel(19)->hours();
        $this->assertReminded(null);
        $this->travel(1)->hours();
        $this->assertReminded("📞 كلّم أحمد تاني، أوردر #{$orderId}", 'مردش مرتين، آخر محاولة من 20 س');

        $this->travel(1)->minutes();
        $this->contact($orderId, 'no_answer');
        $this->travel(1)->hours();
        $this->assertReminded("💬 ابعت آخر رسالة لـ أحمد، أوردر #{$orderId}");

        $this->contact($orderId, 'whatsapp_sent');
        $this->travel(26)->hours();
        $this->assertReminded(null);
        $this->assertSame([$this->customerServiceId], array_values(array_unique(array_column($this->pushes, 'account_id'))));
        $this->assertSame([$orderId], array_values(array_unique(array_column($this->pushes, 'order_id'))));
    }

    public function test_a_reminder_nobody_acted_on_comes_again_the_next_day(): void
    {
        $orderId = $this->createOrder();
        $this->travel(2)->hours();
        $this->assertReminded("📞 كلّم أحمد، أوردر #{$orderId}");

        $this->travel(23)->hours();
        $this->assertReminded(null);
        $this->travel(1)->hours();
        $this->assertReminded("📞 كلّم أحمد، أوردر #{$orderId}");
    }

    #[DataProvider('otherContacts')]
    public function test_other_contacts_are_followed_too(string $result, int $hours, ?string $title): void
    {
        $orderId = $this->createOrder();
        $this->contact($orderId, $result);
        $this->travel($hours)->hours();

        $this->assertReminded($title ? $title . $orderId : null);
        if ($result === 'wrong_number') {
            $this->assertSame([$this->adminId], array_column($this->pushes, 'account_id'));
        }
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: ?string}>
     */
    public static function otherContacts(): array
    {
        return [
            'whatsapp just sent' => ['whatsapp_sent', 4, null],
            'whatsapp without a reply' => ['whatsapp_sent', 24, '📞 كلّم أحمد، أوردر #'],
            'call without a result' => ['called', 4, '✍️ سجّل نتيجة مكالمة أحمد، أوردر #'],
            'wrong number' => ['wrong_number', 0, '⚠️ رقم أحمد غلط، أوردر #'],
            'postponed' => ['postponed', 24, null],
        ];
    }

    public function test_reminders_wait_for_the_working_hours(): void
    {
        $this->travelToCairo('2026-12-28 19:30');
        $orderId = $this->createOrder();

        $this->travelToCairo('2026-12-28 21:30');
        $this->assertReminded(null);
        $this->travelToCairo('2026-12-29 10:59');
        $this->assertReminded(null);
        $this->travelToCairo('2026-12-29 11:00');
        $this->assertReminded("📞 كلّم أحمد، أوردر #{$orderId}");
    }

    public function test_old_confirmed_and_postponed_orders_are_not_followed(): void
    {
        $this->createOrder(['created_at' => Carbon::parse('2026-12-26 23:59', 'Africa/Cairo')->setTimezone(date_default_timezone_get())]);
        $this->createOrder(['order_status' => 'confirmed']);
        $this->createOrder(['scheduled_for' => '2026-12-30']);
        $this->createOrder(['order_type' => 'POS']);

        $this->travel(5)->hours();

        $this->assertReminded(null);
    }

    public function test_the_admins_hear_at_night_which_orders_were_forgotten(): void
    {
        [$calledId, $confirmedId, $forgottenId] = [$this->createOrder(), $this->createOrder(), $this->createOrder()];
        $this->travel(2)->hours();
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->travel(10)->minutes();
        $this->contact($calledId, 'no_answer');
        DB::table('orders')->where('id', $confirmedId)->update(['order_status' => 'confirmed']);
        $this->pushes = [];

        $this->travelToCairo('2026-12-28 22:00');
        $this->artisan(self::COMMAND, ['--summary' => true])->assertSuccessful();

        $this->assertSame([$this->adminId], array_column($this->pushes, 'account_id'));
        $this->assertSame(['📋 متابعة العملاء النهارده: اتابع 2، واتنسى 1', "محدش تابع: #{$forgottenId}"], [$this->pushes[0]['title'], $this->pushes[0]['description']]);
    }

    #[DataProvider('contactsBeforeTheNight')]
    public function test_orders_whose_customer_never_answered_fail_two_days_after_the_last_message(array $results, int $daysPassed, string $paymentStatus, bool $isUnreachable): void
    {
        $orderId = $this->createOrder(['payment_status' => $paymentStatus]);
        foreach ($results as $result) {
            $this->travel(1)->minutes();
            $this->contact($orderId, $result);
        }
        $this->travel($daysPassed)->days();

        $this->assertSame($isUnreachable ? [$orderId] : [], app(ScheduledOrderStatusService::class)->getAbandonedOrders()->pluck('id')->all());
    }

    /**
     * @return array<string, array{0: array<int, string>, 1: int, 2: string, 3: bool}>
     */
    public static function contactsBeforeTheNight(): array
    {
        $threeMissedCalls = ['no_answer', 'no_answer', 'no_answer'];

        return [
            'never answered' => [[...$threeMissedCalls, 'whatsapp_sent'], 2, 'unpaid', true],
            'last message is recent' => [[...$threeMissedCalls, 'whatsapp_sent'], 1, 'unpaid', false],
            'paid' => [[...$threeMissedCalls, 'whatsapp_sent'], 2, 'paid', false],
            'last message not sent' => [$threeMissedCalls, 2, 'unpaid', false],
            'called twice only' => [['no_answer', 'no_answer', 'whatsapp_sent'], 2, 'unpaid', false],
        ];
    }

    public function test_the_reminders_are_scheduled(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $schedules = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command, self::COMMAND))
            ->map(fn ($event) => $event->expression)->values()->all();

        $this->assertSame(['*/5 * * * *', '0 22 * * *'], $schedules);
    }

    private function assertReminded(?string $title, ?string $description = null): void
    {
        $sentBefore = count($this->pushes);
        $this->artisan(self::COMMAND)->assertSuccessful();
        $newPushes = array_slice($this->pushes, $sentBefore);

        $this->assertSame($title === null ? [] : [$title], array_column($newPushes, 'title'));
        if ($description !== null) {
            $this->assertSame($description, $newPushes[0]['description']);
        }
    }

    private function contact(int $orderId, string $result): void
    {
        app(OrderContactService::class)->record(orderId: $orderId, result: $result);
    }

    private function travelToCairo(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Africa/Cairo')->setTimezone(date_default_timezone_get()));
    }

    private function createAccount(DeliveryManAppRole $role): int
    {
        return DB::table('delivery_men')->insertGetId(['f_name' => 'Staff', 'app_role' => $role->value]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createOrder(array $attributes = []): int
    {
        return DB::table('orders')->insertGetId($attributes + [
            'order_status' => 'pending',
            'order_source' => OrderSource::App->value,
            'shipping_address_data' => json_encode(['contact_person_name' => 'أحمد']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTables(): void
    {
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->boolean('is_active')->default(1);
            $table->string('app_role')->default('delivery_man');
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status');
            $table->string('payment_status')->default('unpaid');
            $table->string('order_source')->nullable();
            $table->text('shipping_address_data')->nullable();
            $table->date('scheduled_for')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_11_28_065306_create_order_activity_logs_table.php'))->up();
        (require base_path('database/migrations/2026_12_27_120000_create_order_follow_up_reminders_table.php'))->up();
    }
}
