<?php

namespace Tests\Feature;

use App\Enums\DeliveryManAppRole;
use App\Models\DeliveryMan;
use App\Services\LateDeliveryService;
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
 * The admins hear once about each order its delivery man is an hour late with, and get a summary at the end of the day.
 */
class LateDeliveryAlertsTest extends TestCase
{
    private const COMMAND = 'orders:notify-admins-late-orders';

    private int $adminId;

    /** @var array<int, array{account_id: int, title: string, description: string, order_id: int}> */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTables();
        Carbon::setTestNow(Carbon::parse('2026-12-27 12:00:00', 'Africa/Cairo')->setTimezone(date_default_timezone_get()));
        $this->adminId = $this->createAccount(name: 'Admin', role: DeliveryManAppRole::Admin);
        $this->createAccount(name: 'Service', role: DeliveryManAppRole::CustomerService);

        $service = Mockery::mock(StaffNotificationService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('sendPushNotificationToDeliveryManDevices')
            ->andReturnUsing(function (DeliveryMan $deliveryMan, array $data) {
                $this->pushes[] = ['account_id' => $deliveryMan->id] + $data;
            });
        $this->app->instance(StaffNotificationService::class, $service);
    }

    #[DataProvider('dueTimes')]
    public function test_an_order_is_due_when_the_agreed_period_ends(?string $deliveryPeriod, string $sentOutAt, string $expectedDueAt): void
    {
        $sentOutAt = Carbon::parse($sentOutAt, 'Africa/Cairo')->setTimezone(date_default_timezone_get());

        $dueAt = app(LateDeliveryService::class)->getDueAt(deliveryPeriod: $deliveryPeriod, sentOutAt: $sentOutAt);

        $this->assertSame($expectedDueAt, $dueAt->setTimezone('Africa/Cairo')->format('Y-m-d H:i'));
    }

    /**
     * @return array<string, array{0: ?string, 1: string, 2: string}>
     */
    public static function dueTimes(): array
    {
        $morning = '2026-12-27 10:00';

        return [
            'ready period' => ['من 4 لـ 8', $morning, '2026-12-27 20:00'],
            'before an hour' => ['قبل 2', $morning, '2026-12-27 14:00'],
            'after an hour' => ['بعد 8', $morning, '2026-12-28 00:00'],
            'after an hour at night' => ['بعد 10 بالليل', $morning, '2026-12-28 00:00'],
            'one hour' => ['الساعة 3:30 م', $morning, '2026-12-27 15:30'],
            'morning period' => ['من 10 لـ 11 ص', '2026-12-27 08:00', '2026-12-27 11:00'],
            'morning to evening' => ['من 10 ص لـ 4:30 م', '2026-12-27 08:00', '2026-12-27 16:30'],
            'until midnight' => ['من 8 لـ 12', $morning, '2026-12-28 00:00'],
            'morning until noon' => ['من 9 ص لـ 12', '2026-12-27 08:00', '2026-12-27 12:00'],
            'past midnight' => ['من 9 م لـ 1 ص', $morning, '2026-12-28 01:00'],
            'any time' => ['أي وقت', $morning, '2026-12-27 18:00'],
            'call before' => ['يتكلم قبلها', $morning, '2026-12-27 18:00'],
            'no period' => [null, $morning, '2026-12-27 18:00'],
            'went out after its period' => ['من 4 لـ 8', '2026-12-27 21:00', '2026-12-28 05:00'],
        ];
    }

    public function test_the_admins_hear_once_and_in_one_push_about_the_orders_an_hour_late(): void
    {
        $courierId = $this->createAccount(name: 'محمود', role: DeliveryManAppRole::DeliveryMan);
        $firstOrderId = $this->createOrderOut(courierId: $courierId, deliveryPeriod: 'من 2 لـ 4');
        $secondOrderId = $this->createOrderOut(courierId: $courierId, deliveryPeriod: 'من 3 لـ 4');
        $this->createOrderOut(courierId: $courierId, deliveryPeriod: 'من 2 لـ 4', status: 'delivered');
        $this->createOrderOut(courierId: null, deliveryPeriod: 'من 2 لـ 4');

        $this->travelTo(now()->addHours(4)->addMinutes(59));
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertSame([], $this->pushes);

        $this->travel(4)->minutes();
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertSame([$this->adminId], array_column($this->pushes, 'account_id'));
        $this->assertSame('⏰ أوردرات متأخرة: 2', $this->pushes[0]['title']);
        $this->assertSame("#{$firstOrderId} • محمود • متأخر 1 س و3 د\n#{$secondOrderId} • محمود • متأخر 1 س و3 د", $this->pushes[0]['description']);
    }

    public function test_without_a_period_the_time_counts_from_the_first_order_the_delivery_man_delivers(): void
    {
        $courierId = $this->createAccount(name: 'محمود', role: DeliveryManAppRole::DeliveryMan);
        $otherCourierId = $this->createAccount(name: 'علي', role: DeliveryManAppRole::DeliveryMan);
        $this->createOrderDelivered(courierId: $courierId);
        $this->travel(1)->minutes();
        $orderId = $this->createOrderOut(courierId: $courierId, deliveryPeriod: 'أي وقت');
        $otherOrderId = $this->createOrderOut(courierId: $otherCourierId, deliveryPeriod: null);

        $this->travel(5)->hours();
        $this->createOrderDelivered(courierId: $courierId);
        $this->travel(4)->hours();
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertSame(["#{$otherOrderId} • علي • متأخر 1 س"], array_column($this->pushes, 'description'));

        $this->travel(3)->hours();
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->createOrderDelivered(courierId: $otherCourierId);
        $this->travel(9)->hours();
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertSame([$otherOrderId, $orderId], array_column($this->pushes, 'order_id'));
    }

    public function test_the_day_summary_counts_the_late_orders_of_each_delivery_man(): void
    {
        $mahmoudId = $this->createAccount(name: 'محمود', role: DeliveryManAppRole::DeliveryMan);
        $aliId = $this->createAccount(name: 'علي', role: DeliveryManAppRole::DeliveryMan);
        $aliOrderId = $this->createOrderOut(courierId: $aliId, deliveryPeriod: 'قبل 2');
        $deliveredLateId = $this->createOrderOut(courierId: $mahmoudId, deliveryPeriod: 'قبل 2');
        $stillOutId = $this->createOrderOut(courierId: $mahmoudId, deliveryPeriod: 'قبل 2');

        $this->travel(4)->hours();
        $this->artisan(self::COMMAND)->assertSuccessful();
        DB::table('orders')->whereIn('id', [$aliOrderId, $deliveredLateId])->update(['order_status' => 'delivered']);
        $this->pushes = [];
        $this->travelTo(Carbon::parse('2026-12-27 23:30', 'Africa/Cairo')->setTimezone(date_default_timezone_get()));
        $this->artisan(self::COMMAND, ['--summary' => true])->assertSuccessful();

        $this->assertSame([$this->adminId], array_column($this->pushes, 'account_id'));
        $this->assertSame('📋 ملخص التأخير النهارده: 3 أوردر (1 لسه متسلمش)', $this->pushes[0]['title']);
        $this->assertSame("محمود: 2 (#{$stillOutId}، #{$deliveredLateId})\nعلي: 1 (#{$aliOrderId})", $this->pushes[0]['description']);

        $this->travel(1)->days();
        $this->artisan(self::COMMAND, ['--summary' => true])->assertSuccessful();
        $this->assertCount(1, $this->pushes);
    }

    public function test_the_checks_are_scheduled(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $schedules = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command, 'late-orders') || str_contains($event->command, 'without-delivery-man'))
            ->map(fn ($event) => $event->expression)->values()->all();

        $this->assertSame(['*/5 * * * *', '*/5 * * * *', '30 23 * * *'], $schedules);
    }

    private function createAccount(string $name, DeliveryManAppRole $role): int
    {
        return DB::table('delivery_men')->insertGetId(['f_name' => $name, 'app_role' => $role->value]);
    }

    private function createOrderDelivered(int $courierId): void
    {
        $orderId = DB::table('orders')->insertGetId(['order_status' => 'delivered', 'delivery_man_id' => $courierId]);
        DB::table('order_status_histories')->insert(['order_id' => $orderId, 'status' => 'delivered', 'created_at' => now()]);
    }

    private function createOrderOut(?int $courierId, ?string $deliveryPeriod, string $status = 'out_for_delivery'): int
    {
        $orderId = DB::table('orders')->insertGetId(['order_status' => $status, 'delivery_man_id' => $courierId, 'delivery_period' => $deliveryPeriod, 'updated_at' => now()]);
        DB::table('order_status_histories')->insert(['order_id' => $orderId, 'status' => 'out_for_delivery', 'created_at' => now()]);

        return $orderId;
    }

    private function createTables(): void
    {
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('f_name')->nullable();
            $table->string('l_name')->nullable();
            $table->boolean('is_active')->default(1);
            $table->string('app_role')->default('delivery_man');
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status');
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->dateTime('deliveryman_assigned_at')->nullable();
            $table->string('delivery_period')->nullable();
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('status');
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_12_27_100000_create_late_delivery_alerts_table.php'))->up();
    }
}
