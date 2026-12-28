<?php

namespace Tests\Feature;

use App\Contracts\Repositories\OrderRepositoryInterface;
use App\Models\Order;
use App\Services\DeliveryAppStaffOrderCreateService;
use App\Services\DeliveryAppStaffService;
use App\Services\OrderStatusUpdateService;
use App\Services\ScheduledOrderStatusService;
use App\Services\StaffNotificationService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class ScheduledOrdersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        (require base_path('database/migrations/2026_11_28_065306_create_order_activity_logs_table.php'))->up();
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('status');
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status')->default('pending');
            $table->string('order_source')->nullable();
            $table->string('external_order_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->text('shipping_address_data')->nullable();
            $table->date('scheduled_for')->nullable();
            $table->string('delivery_period', 50)->nullable();
            $table->string('governorate', 100)->nullable();
            $table->string('area', 100)->nullable();
            $table->timestamps();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->boolean('is_active')->default(1);
            $table->string('app_role')->default('delivery_man');
            $table->timestamps();
        });
    }

    private function createOrder(string $status, ?string $scheduledFor, string $type = 'default_type'): int
    {
        return DB::table('orders')->insertGetId([
            'order_status' => $status,
            'order_type' => $type,
            'scheduled_for' => $scheduledFor,
            'created_at' => now(),
        ]);
    }

    public function test_postponed_scope_returns_only_open_orders_whose_day_has_not_come(): void
    {
        $cairoToday = now(config('order_regions.timezone'));
        $postponedPending = $this->createOrder(status: 'pending', scheduledFor: $cairoToday->copy()->addDay()->format('Y-m-d'));
        $postponedConfirmed = $this->createOrder(status: 'confirmed', scheduledFor: $cairoToday->copy()->addDays(2)->format('Y-m-d'));
        $this->createOrder(status: 'processing', scheduledFor: $cairoToday->format('Y-m-d'));
        $this->createOrder(status: 'pending', scheduledFor: $cairoToday->copy()->subDay()->format('Y-m-d'));
        $this->createOrder(status: 'pending', scheduledFor: null);
        $this->createOrder(status: 'delivered', scheduledFor: $cairoToday->copy()->addDay()->format('Y-m-d'));
        $this->createOrder(status: 'canceled', scheduledFor: $cairoToday->copy()->addDay()->format('Y-m-d'));

        $ids = Order::postponed()->orderBy('id')->pluck('id')->all();

        $this->assertSame([$postponedPending, $postponedConfirmed], $ids);
    }

    public function test_staff_service_updates_and_clears_scheduled_day(): void
    {
        $orderId = $this->createOrder(status: 'pending', scheduledFor: null);
        $service = app(DeliveryAppStaffService::class);

        $service->updateScheduledFor(orderId: $orderId, scheduledFor: '2026-11-16');
        $this->assertSame('2026-11-16', Order::findOrFail($orderId)['scheduled_for']->format('Y-m-d'));

        $service->updateScheduledFor(orderId: $orderId, scheduledFor: null);
        $this->assertNull(Order::findOrFail($orderId)['scheduled_for']);
    }

    public function test_staff_service_ignores_pos_orders_when_updating_scheduled_day(): void
    {
        $orderId = $this->createOrder(status: 'pending', scheduledFor: null, type: 'POS');

        app(DeliveryAppStaffService::class)->updateScheduledFor(orderId: $orderId, scheduledFor: '2026-11-16');

        $this->assertNull(Order::findOrFail($orderId)['scheduled_for']);
    }

    public function test_staff_postponed_count_ignores_status_and_postponed_filters(): void
    {
        $this->createOrder(status: 'pending', scheduledFor: now(config('order_regions.timezone'))->addDay()->format('Y-m-d'));
        $this->createOrder(status: 'pending', scheduledFor: null);
        $this->createOrder(status: 'delivered', scheduledFor: '2026-11-12');
        $service = app(DeliveryAppStaffService::class);

        $this->assertSame(1, $service->getPostponedCount(filters: []));
        $this->assertSame(1, $service->getPostponedCount(filters: ['status' => 'delivered', 'postponed' => '1']));
    }

    public function test_staff_create_order_accepts_only_today_or_later_scheduled_day(): void
    {
        $rules = ['scheduled_for' => DeliveryAppStaffOrderCreateService::getValidationRules()['scheduled_for']];

        $this->assertTrue(Validator::make(['scheduled_for' => now(config('order_regions.timezone'))->addDay()->format('Y-m-d')], $rules)->passes());
        $this->assertTrue(Validator::make(['scheduled_for' => null], $rules)->passes());
        $this->assertTrue(Validator::make(['scheduled_for' => now(config('order_regions.timezone'))->subDay()->format('Y-m-d')], $rules)->fails());
    }

    public function test_scheduled_day_is_serialized_as_plain_date_for_the_apps(): void
    {
        $orderId = $this->createOrder(status: 'pending', scheduledFor: '2026-11-16');

        $this->assertSame('2026-11-16', Order::findOrFail($orderId)->toArray()['scheduled_for']);
    }

    public function test_due_today_notification_counts_only_open_orders_scheduled_for_today(): void
    {
        $this->createOrder(status: 'pending', scheduledFor: now(config('order_regions.timezone'))->format('Y-m-d'));
        $this->createOrder(status: 'confirmed', scheduledFor: now(config('order_regions.timezone'))->format('Y-m-d'));
        $this->createOrder(status: 'delivered', scheduledFor: now(config('order_regions.timezone'))->format('Y-m-d'));
        $this->createOrder(status: 'pending', scheduledFor: now(config('order_regions.timezone'))->addDay()->format('Y-m-d'));
        $this->createOrder(status: 'pending', scheduledFor: now(config('order_regions.timezone'))->format('Y-m-d'), type: 'POS');

        $this->assertSame(2, app(StaffNotificationService::class)->notifyPostponedOrdersDueToday());
    }

    public function test_governorate_scope_returns_only_orders_with_an_assigned_governorate(): void
    {
        $alexandria = DB::table('orders')->insertGetId(['governorate' => 'الإسكندرية']);
        $this->createOrder(status: 'pending', scheduledFor: null);
        $aswan = DB::table('orders')->insertGetId(['governorate' => 'أسوان']);

        $this->assertSame([$alexandria, $aswan], Order::governorate()->orderBy('id')->pluck('id')->all());
    }

    public function test_governorate_orders_leave_the_main_list_from_confirmation_until_delivery(): void
    {
        $cairoPending = $this->createOrder(status: 'pending', scheduledFor: null);
        $governoratePending = DB::table('orders')->insertGetId(['governorate' => 'أسوان', 'order_status' => 'pending']);
        foreach (['confirmed', 'processing', 'out_for_delivery'] as $openStatus) {
            DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => $openStatus]);
        }
        $governorateDelivered = DB::table('orders')->insertGetId(['governorate' => 'أسوان', 'order_status' => 'delivered']);

        $this->assertSame([$cairoPending, $governoratePending, $governorateDelivered], Order::withoutOpenGovernorateOrders()->orderBy('id')->pluck('id')->all());

        $service = app(DeliveryAppStaffService::class);
        $this->assertSame(['delivered' => 1, 'pending' => 2], $service->getStatusCounts(filters: [])->sortKeys()->all());
        $this->assertSame(['confirmed' => 1, 'out_for_delivery' => 1, 'pending' => 1, 'processing' => 1], $service->getStatusCounts(filters: ['governorates' => '1'])->sortKeys()->all());
        $this->assertSame(4, $service->getGovernoratesCount(filters: []));
    }

    public function test_orders_are_filtered_and_counted_by_delivery_period(): void
    {
        $create = fn (string $status, ?string $period): int => DB::table('orders')->insertGetId(['order_status' => $status, 'delivery_period' => $period]);
        $afternoon = [$create('confirmed', 'من 2 لـ 6'), $create('processing', 'من 2 لـ 6')];
        $deliveredAfternoon = $create('delivered', 'من 2 لـ 6');
        $specific = [$create('confirmed', 'الساعة 3:30 م'), $create('confirmed', 'بعد العشا')];
        $withoutPeriod = $create('confirmed', null);
        $create('pending', null);
        $create('delivered', null);

        $getIds = fn (array $filters): array => app(OrderRepositoryInterface::class)
            ->getListWhereIn(orderBy: ['id' => 'asc'], filters: $filters, dataLimit: 'all')->pluck('id')->all();
        $this->assertSame([...$afternoon, $deliveredAfternoon], $getIds(['delivery_period' => 'من 2 لـ 6']));
        $this->assertSame($specific, $getIds(['delivery_period' => 'specific']));
        $this->assertSame([$withoutPeriod], $getIds(['delivery_period' => 'none']));

        $service = app(DeliveryAppStaffService::class);
        $this->assertSame(['confirmed' => 1, 'processing' => 1], $service->getStatusCounts(filters: ['delivery_period' => 'من 2 لـ 6'])->sortKeys()->all());
        $getCounts = fn (array $filters): array => array_filter(array_column($service->getDeliveryPeriodCounts(filters: $filters), 'count', 'value'));
        $this->assertSame(['من 2 لـ 6' => 2, 'specific' => 2, 'none' => 1], $getCounts(['delivery_period' => 'specific']));
        $this->assertSame(['من 2 لـ 6' => 1], $getCounts(['status' => 'processing']));
    }

    public function test_a_delivery_man_filter_shows_his_governorate_orders_too(): void
    {
        DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => 'confirmed', 'delivery_man_id' => 7]);
        DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => 'confirmed', 'delivery_man_id' => 8]);

        $service = app(DeliveryAppStaffService::class);

        $this->assertSame(['confirmed' => 1], $service->getStatusCounts(filters: ['delivery_man_id' => 7])->all());
        $this->assertSame([], $service->getStatusCounts(filters: [])->all());
    }

    public function test_searching_the_main_list_finds_confirmed_governorate_orders(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('phone')->nullable();
        });
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('seller_id')->nullable();
        });
        $governorateOrder = DB::table('orders')->insertGetId(['governorate' => 'أسوان', 'order_status' => 'confirmed', 'shipping_address_data' => '{"phone":"01000000001"}']);
        DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => 'confirmed', 'shipping_address_data' => '{"phone":"01000000002"}']);

        $service = app(DeliveryAppStaffService::class);

        $this->assertSame([$governorateOrder], $service->getOrders(filters: ['search' => '01000000001'], limit: 20, offset: 1)->getCollection()->pluck('id')->all());
        $this->assertSame(['confirmed' => 1], $service->getStatusCounts(filters: ['search' => '01000000001'])->all());
        $this->assertSame([], $service->getStatusCounts(filters: ['search' => ''])->all());
    }

    public function test_packing_list_is_split_between_the_cairo_and_alexandria_warehouses(): void
    {
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('seller_id')->nullable();
        });
        $cairo = DB::table('orders')->insertGetId(['governorate' => 'القاهرة', 'order_status' => 'processing']);
        $withoutGovernorate = DB::table('orders')->insertGetId(['governorate' => null, 'order_status' => 'processing']);
        $aswan = DB::table('orders')->insertGetId(['governorate' => 'أسوان', 'order_status' => 'processing']);
        $alexandria = DB::table('orders')->insertGetId(['governorate' => 'الإسكندرية', 'order_status' => 'processing']);
        DB::table('orders')->insert(['governorate' => 'الإسكندرية', 'order_status' => 'confirmed']);

        $service = app(DeliveryAppStaffService::class);
        $getIds = fn (array $filters): array => $service->getOrders(filters: ['status' => 'processing', ...$filters], limit: 20, offset: 1)->getCollection()->pluck('id')->sort()->values()->all();

        $this->assertSame([$cairo, $withoutGovernorate, $aswan], $getIds(['packing_warehouse' => 'cairo']));
        $this->assertSame([$alexandria], $getIds(['packing_warehouse' => 'alexandria']));
        $this->assertSame([$cairo, $withoutGovernorate], $getIds([]));
        $this->assertSame(['cairo' => 3, 'alexandria' => 1], $service->getPackingWarehouseCounts(filters: ['status' => 'processing', 'packing_warehouse' => 'alexandria']));
        $this->assertSame([], $service->getPackingWarehouseCounts(filters: ['status' => 'confirmed']));
    }

    public function test_staff_service_assigns_and_clears_governorate_but_ignores_pos_orders(): void
    {
        $orderId = $this->createOrder(status: 'pending', scheduledFor: null);
        $posOrderId = $this->createOrder(status: 'pending', scheduledFor: null, type: 'POS');
        $service = app(DeliveryAppStaffService::class);

        $service->updateGovernorate(orderId: $orderId, governorate: 'الإسكندرية');
        $service->updateGovernorate(orderId: $posOrderId, governorate: 'الإسكندرية');
        $this->assertSame('الإسكندرية', Order::findOrFail($orderId)['governorate']);
        $this->assertNull(Order::findOrFail($posOrderId)['governorate']);

        $service->updateGovernorate(orderId: $orderId, governorate: null);
        $this->assertNull(Order::findOrFail($orderId)['governorate']);
    }

    public function test_governorate_options_exclude_greater_cairo(): void
    {
        $options = config('order_regions.governorates');

        $this->assertContains('الإسكندرية', $options);
        $this->assertNotContains('القاهرة', $options);
        $this->assertNotContains('الجيزة', $options);
    }

    public function test_cairo_and_giza_orders_stay_in_the_main_list_and_never_count_as_governorates(): void
    {
        $cairo = DB::table('orders')->insertGetId(['governorate' => 'القاهرة', 'area' => 'المعادي', 'order_status' => 'confirmed']);
        $giza = DB::table('orders')->insertGetId(['governorate' => 'الجيزة', 'order_status' => 'pending']);
        DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => 'confirmed']);

        $this->assertSame([$cairo, $giza], Order::withoutOpenGovernorateOrders()->orderBy('id')->pluck('id')->all());
        $this->assertSame(1, Order::governorate()->count());
        $this->assertSame(1, app(DeliveryAppStaffService::class)->getGovernoratesCount(filters: []));
    }

    public function test_staff_orders_filter_and_count_by_governorate_and_area(): void
    {
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('seller_id')->default(0);
        });
        $maadi = DB::table('orders')->insertGetId(['governorate' => 'القاهرة', 'area' => 'المعادي', 'order_status' => 'confirmed']);
        DB::table('orders')->insert(['governorate' => 'القاهرة', 'area' => 'المعادي', 'order_status' => 'pending']);
        $cairoWithoutArea = DB::table('orders')->insertGetId(['governorate' => 'القاهرة', 'order_status' => 'pending', 'created_at' => now()]);
        DB::table('orders')->insert(['governorate' => 'الجيزة', 'area' => 'فيصل', 'order_status' => 'pending']);
        $unassigned = $this->createOrder(status: 'pending', scheduledFor: null);
        $service = app(DeliveryAppStaffService::class);

        $regionCounts = $service->getRegionCounts(filters: ['governorate' => 'القاهرة', 'status' => 'pending']);
        $this->assertSame(['none' => 1, 'الجيزة' => 1, 'القاهرة' => 2], $regionCounts['governorates']->sortKeys()->all());
        $this->assertSame(['none' => 1, 'المعادي' => 1], $regionCounts['areas']->sortKeys()->all());
        $this->assertSame(['القاهرة', 'الجيزة'], $regionCounts['greater_cairo']);

        $this->assertSame([$maadi], $service->getOrders(filters: ['governorate' => 'القاهرة', 'area' => 'المعادي', 'status' => 'confirmed'], limit: 20, offset: 1)->getCollection()->pluck('id')->all());
        $this->assertSame([$cairoWithoutArea], $service->getOrders(filters: ['governorate' => 'القاهرة', 'area' => 'none'], limit: 20, offset: 1)->getCollection()->pluck('id')->all());
        $this->assertSame([$unassigned], $service->getOrders(filters: ['governorate' => 'none'], limit: 20, offset: 1)->getCollection()->pluck('id')->all());
        $this->assertSame([], $service->getRegionCounts(filters: ['governorate' => 'none'])['areas']->all());
    }

    public function test_orders_from_before_regions_were_tracked_never_count_as_needing_one(): void
    {
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('seller_id')->default(0);
        });
        $recentWithoutRegion = DB::table('orders')->insertGetId(['order_status' => 'delivered', 'created_at' => '2026-12-14 10:00:00']);
        DB::table('orders')->insert(['order_status' => 'delivered', 'created_at' => '2026-12-13 23:00:00']);
        DB::table('orders')->insert(['order_status' => 'delivered', 'governorate' => 'الجيزة', 'created_at' => '2026-11-01 10:00:00']);
        $service = app(DeliveryAppStaffService::class);

        $this->assertSame(['none' => 1, 'الجيزة' => 1], $service->getRegionCounts(filters: [])['governorates']->sortKeys()->all());
        $this->assertSame([$recentWithoutRegion], $service->getOrders(filters: ['governorate' => 'none'], limit: 20, offset: 1)->getCollection()->pluck('id')->all());
    }

    public function test_staff_service_keeps_an_area_only_inside_its_governorate(): void
    {
        $orderId = $this->createOrder(status: 'pending', scheduledFor: null);
        $service = app(DeliveryAppStaffService::class);

        $service->updateGovernorate(orderId: $orderId, governorate: 'الجيزة', area: 'فيصل');
        $this->assertSame(['الجيزة', 'فيصل'], [Order::findOrFail($orderId)['governorate'], Order::findOrFail($orderId)['area']]);

        $service->updateGovernorate(orderId: $orderId, governorate: 'القاهرة', area: 'فيصل');
        $this->assertSame(['القاهرة', null], [Order::findOrFail($orderId)['governorate'], Order::findOrFail($orderId)['area']]);

        $service->updateGovernorate(orderId: $orderId, governorate: 'أسوان', area: 'المعادي');
        $this->assertNull(Order::findOrFail($orderId)['area']);
    }

    public function test_every_greater_cairo_area_list_is_unique_and_cairo_and_giza_are_assignable(): void
    {
        $this->assertSame(['القاهرة', 'الجيزة'], array_slice(Order::getAssignableGovernorates(), 0, 2));
        foreach (Order::getGreaterCairoGovernorates() as $governorate) {
            $areas = Order::getGovernorateAreas(governorate: $governorate);
            $this->assertNotEmpty($areas);
            $this->assertSame($areas, array_values(array_unique($areas)));
        }
        $this->assertSame([], Order::getGovernorateAreas(governorate: 'أسوان'));
    }

    public function test_postponed_orders_are_listed_and_counted_only_under_postponed(): void
    {
        $tomorrow = now(config('order_regions.timezone'))->addDay()->format('Y-m-d');
        $regular = $this->createOrder(status: 'confirmed', scheduledFor: null);
        $postponed = $this->createOrder(status: 'confirmed', scheduledFor: $tomorrow);
        $postponedGovernorate = DB::table('orders')->insertGetId(['governorate' => 'أسوان', 'order_status' => 'pending', 'scheduled_for' => $tomorrow]);
        DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => 'pending']);
        DB::table('orders')->insert(['order_status' => 'confirmed', 'scheduled_for' => $tomorrow, 'delivery_man_id' => 7]);
        $service = app(DeliveryAppStaffService::class);

        $this->assertSame(['confirmed' => 1, 'pending' => 1], $service->getStatusCounts(filters: [])->sortKeys()->all());
        $this->assertSame(1, $service->getGovernoratesCount(filters: []));
        $this->assertSame(3, $service->getPostponedCount(filters: []));
        $this->assertSame(['confirmed' => 2, 'pending' => 1], $service->getStatusCounts(filters: ['postponed' => '1'])->sortKeys()->all());
        $this->assertSame(['confirmed' => 1], $service->getStatusCounts(filters: ['delivery_man_id' => 7])->all());
        $this->assertNotContains($postponed, Order::withoutPostponed()->pluck('id')->all());
        $this->assertContains($regular, Order::withoutPostponed()->pluck('id')->all());
        $this->assertNotContains($postponedGovernorate, Order::withoutPostponed()->pluck('id')->all());
    }

    public function test_open_unconfirmed_orders_postponed_to_today_are_started(): void
    {
        $today = now(config('order_regions.timezone'))->format('Y-m-d');
        $governoratePending = DB::table('orders')->insertGetId(['governorate' => 'أسوان', 'scheduled_for' => $today, 'order_status' => 'pending']);
        $cairoPending = $this->createOrder(status: 'pending', scheduledFor: $today);
        $this->createOrder(status: 'confirmed', scheduledFor: $today);
        $processing = $this->createOrder(status: 'processing', scheduledFor: $today);
        $outForDelivery = $this->createOrder(status: 'out_for_delivery', scheduledFor: $today);
        $this->createOrder(status: 'canceled', scheduledFor: $today);
        $this->createOrder(status: 'pending', scheduledFor: now(config('order_regions.timezone'))->addDay()->format('Y-m-d'));
        $this->createOrder(status: 'pending', scheduledFor: now(config('order_regions.timezone'))->subDay()->format('Y-m-d'));
        $this->createOrder(status: 'pending', scheduledFor: null);
        $this->createOrder(status: 'pending', scheduledFor: $today, type: 'POS');

        $ids = app(ScheduledOrderStatusService::class)->getOrdersToStartToday()->pluck('id')->sort()->values()->all();

        $this->assertSame([$governoratePending, $cairoPending, $processing, $outForDelivery], $ids);
    }

    public function test_start_postponed_command_confirms_due_orders_through_the_order_status_service(): void
    {
        $today = now(config('order_regions.timezone'))->format('Y-m-d');
        $failing = $this->createOrder(status: 'pending', scheduledFor: $today);
        $pending = $this->createOrder(status: 'pending', scheduledFor: $today);
        $processing = $this->createOrder(status: 'processing', scheduledFor: $today);
        $this->createOrder(status: 'pending', scheduledFor: null);

        $this->mock(OrderStatusUpdateService::class, function (MockInterface $mock) use ($failing, $pending, $processing) {
            $mock->shouldReceive('updateStatus')->once()->with($failing, 'confirmed', 0, 'admin', true)->andThrow(new RuntimeException('stock error'));
            foreach ([$pending, $processing] as $orderId) {
                $mock->shouldReceive('updateStatus')->once()->with($orderId, 'confirmed', 0, 'admin', true)->andReturnUsing(fn () => ['status' => DB::table('orders')->where('id', $orderId)->update(['order_status' => 'confirmed'])]);
            }
        });

        $this->artisan('orders:start-postponed')->expectsOutput('2 postponed orders moved to confirmed.')->assertSuccessful();
        DB::table('orders')->where('id', $failing)->update(['order_status' => 'confirmed']);
        $this->artisan('orders:start-postponed')->expectsOutput('0 postponed orders moved to confirmed.')->assertSuccessful();
    }

    public function test_postponed_orders_are_started_then_staff_notified_at_cairo_midnight(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $events = collect(app(Schedule::class)->events())->values();
        $startIndex = $events->search(fn ($event) => str_contains($event->command, 'orders:start-postponed'));
        $notifyIndex = $events->search(fn ($event) => str_contains($event->command, 'orders:notify-postponed-due-today'));

        $this->assertNotFalse($startIndex);
        $this->assertNotFalse($notifyIndex);
        $this->assertLessThan($notifyIndex, $startIndex);
        foreach ([$events[$startIndex], $events[$notifyIndex]] as $event) {
            $this->assertSame('0 0 * * *', $event->expression);
            $this->assertSame('Africa/Cairo', $event->timezone);
        }
    }

    public function test_postponed_and_governorates_counters_cover_every_date(): void
    {
        $lastMonth = now()->subMonth();
        DB::table('orders')->insert(['scheduled_for' => now(config('order_regions.timezone'))->addWeek()->format('Y-m-d'), 'order_status' => 'pending', 'updated_at' => $lastMonth]);
        DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => 'confirmed', 'updated_at' => $lastMonth]);
        DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => 'delivered', 'updated_at' => $lastMonth]);
        DB::table('orders')->insert(['order_status' => 'pending', 'updated_at' => now()]);
        $todayFilters = ['date_type' => 'today', 'date_from' => now()->format('Y-m-d'), 'date_to' => now()->format('Y-m-d'), 'status' => 'pending'];
        $service = app(DeliveryAppStaffService::class);

        $this->assertSame(1, $service->getPostponedCount(filters: $todayFilters));
        $this->assertSame(1, $service->getGovernoratesCount(filters: $todayFilters));
    }

    public function test_governorates_list_shows_only_open_orders(): void
    {
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('seller_id')->default(0);
        });
        $open = DB::table('orders')->insertGetId(['governorate' => 'أسوان', 'order_status' => 'processing']);
        DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => 'delivered']);
        DB::table('orders')->insert(['governorate' => 'أسوان', 'order_status' => 'canceled']);

        $orders = app(DeliveryAppStaffService::class)->getOrders(filters: ['governorates' => '1'], limit: 20, offset: 1);

        $this->assertSame([$open], $orders->getCollection()->pluck('id')->all());
    }
}
