<?php

namespace Tests\Feature;

use App\Contracts\Repositories\OrderRepositoryInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Filtering the admin orders list by a delivery man and a date lists his work that day: the orders he was given
 * that day and the orders he delivered that day, not only those placed that day.
 */
class AdminOrderDeliveryManDateFilterTest extends TestCase
{
    private const DELIVERY_MAN_ID = 9;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status')->default('pending');
            $table->string('seller_is')->default('admin');
            $table->unsignedBigInteger('seller_id')->default(1);
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->timestamp('deliveryman_assigned_at')->nullable();
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('status');
            $table->timestamps();
        });

        Carbon::setTestNow(Carbon::parse('2026-12-21 14:00:00', config('order_regions.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createOrder(string $placedAt, ?int $deliveryManId = self::DELIVERY_MAN_ID, ?string $assignedAt = null, string $status = 'out_for_delivery'): int
    {
        return DB::table('orders')->insertGetId([
            'order_status' => $status,
            'delivery_man_id' => $deliveryManId,
            'deliveryman_assigned_at' => $assignedAt === null ? null : $this->toStored(time: $assignedAt),
            'created_at' => $this->toStored(time: $placedAt),
            'updated_at' => $this->toStored(time: $placedAt),
        ]);
    }

    /** Timestamps are stored in app.timezone; the test writes them as Cairo times. */
    private function toStored(string $time): string
    {
        return Carbon::parse($time, config('order_regions.timezone'))->setTimezone(config('app.timezone'))->toDateTimeString();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<int>
     */
    private function listedOrderIds(array $filters): array
    {
        return app(OrderRepositoryInterface::class)
            ->getListWhereIn(orderBy: ['id' => 'asc'], filters: $filters, dataLimit: 'all')
            ->pluck('id')->all();
    }

    public function test_today_for_a_delivery_man_lists_the_orders_he_was_given_today(): void
    {
        $placedYesterdayGivenToday = $this->createOrder(placedAt: '2026-12-20 18:00:00', assignedAt: '2026-12-21 09:00:00', status: 'delivered');
        $placedTodayGivenToday = $this->createOrder(placedAt: '2026-12-21 08:00:00', assignedAt: '2026-12-21 10:00:00');
        $this->createOrder(placedAt: '2026-12-19 12:00:00', assignedAt: '2026-12-20 09:00:00');
        $placedTodayWithoutRecordedAssignment = $this->createOrder(placedAt: '2026-12-21 07:00:00');
        $this->createOrder(placedAt: '2026-12-21 09:00:00', deliveryManId: 4, assignedAt: '2026-12-21 09:30:00');

        $filters = ['date_type' => 'today', 'delivery_man_id' => self::DELIVERY_MAN_ID, 'filter' => 'all'];

        $this->assertSame([$placedYesterdayGivenToday, $placedTodayGivenToday, $placedTodayWithoutRecordedAssignment], $this->listedOrderIds(filters: $filters));
        $this->assertSame(
            ['delivered' => 1, 'out_for_delivery' => 2],
            collect(app(OrderRepositoryInterface::class)->getStatusCounts(filters: $filters))->filter()->sortKeys()->all(),
        );
    }

    public function test_today_for_a_delivery_man_adds_the_orders_he_delivered_today_after_getting_them_earlier(): void
    {
        $deliveredToday = $this->createOrder(placedAt: '2026-12-19 12:00:00', assignedAt: '2026-12-20 09:00:00', status: 'delivered');
        DB::table('order_status_histories')->insert(['order_id' => $deliveredToday, 'status' => 'delivered', 'created_at' => $this->toStored(time: '2026-12-21 11:00:00')]);
        $deliveredYesterday = $this->createOrder(placedAt: '2026-12-19 12:00:00', assignedAt: '2026-12-20 09:00:00', status: 'delivered');
        DB::table('order_status_histories')->insert(['order_id' => $deliveredYesterday, 'status' => 'delivered', 'created_at' => $this->toStored(time: '2026-12-20 18:00:00')]);
        $this->createOrder(placedAt: '2026-12-19 12:00:00', assignedAt: '2026-12-20 09:00:00');

        $filters = ['date_type' => 'today', 'delivery_man_id' => self::DELIVERY_MAN_ID, 'filter' => 'all'];

        $this->assertSame([$deliveredToday], $this->listedOrderIds(filters: $filters));
        $this->assertSame(['delivered' => 1], collect(app(OrderRepositoryInterface::class)->getStatusCounts(filters: $filters))->filter()->all());
    }

    public function test_a_custom_day_for_a_delivery_man_reads_the_assignment_day(): void
    {
        $givenOnTheDay = $this->createOrder(placedAt: '2026-12-18 12:00:00', assignedAt: '2026-12-19 10:00:00');
        $this->createOrder(placedAt: '2026-12-19 12:00:00', assignedAt: '2026-12-20 10:00:00');

        $filters = ['date_type' => 'custom_date', 'from' => '2026-12-19', 'to' => '2026-12-19', 'delivery_man_id' => self::DELIVERY_MAN_ID, 'filter' => 'all'];

        $this->assertSame([$givenOnTheDay], $this->listedOrderIds(filters: $filters));
    }

    public function test_without_a_delivery_man_today_still_means_placed_today(): void
    {
        $this->createOrder(placedAt: '2026-12-20 18:00:00', assignedAt: '2026-12-21 09:00:00');
        $placedToday = $this->createOrder(placedAt: '2026-12-21 08:00:00', deliveryManId: null);

        $this->assertSame([$placedToday], $this->listedOrderIds(filters: ['date_type' => 'today', 'filter' => 'all']));
    }
}
