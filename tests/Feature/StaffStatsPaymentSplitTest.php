<?php

namespace Tests\Feature;

use App\Services\DeliveryAppStaffService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The admin stats screen shows all delivered sales, split into paid online and offline (unpaid, cash).
 */
class StaffStatsPaymentSplitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_type')->default('default_type');
            $table->string('order_status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->string('order_source')->nullable();
            $table->string('payment_method')->nullable();
            $table->decimal('order_amount', 24, 3)->default(0);
            $table->decimal('shipping_cost', 24, 3)->default(0);
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->timestamp('deliveryman_assigned_at')->nullable();
            $table->string('cause')->nullable();
            $table->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->boolean('is_online')->default(0);
            $table->string('app_role')->default('delivery_man');
            $table->timestamps();
        });
    }

    private function createDeliveredOrder(string $paymentStatus, float $amount, string $deliveredOn): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'order_status' => 'delivered',
            'payment_status' => $paymentStatus,
            'order_amount' => $amount,
            'updated_at' => $deliveredOn,
        ]);
        DB::table('order_status_histories')->insert(['order_id' => $orderId, 'status' => 'delivered', 'created_at' => $deliveredOn]);
    }

    public function test_delivered_sales_total_includes_paid_and_unpaid_and_splits_them(): void
    {
        $this->createDeliveredOrder(paymentStatus: 'paid', amount: 500, deliveredOn: '2026-11-28 10:00:00');
        $this->createDeliveredOrder(paymentStatus: 'paid', amount: 250, deliveredOn: '2026-11-28 11:00:00');
        $this->createDeliveredOrder(paymentStatus: 'unpaid', amount: 300, deliveredOn: '2026-11-28 12:00:00');
        $this->createDeliveredOrder(paymentStatus: 'unpaid', amount: 999, deliveredOn: '2026-11-27 12:00:00');

        $stats = app(DeliveryAppStaffService::class)->getStats(dateFrom: Carbon::parse('2026-11-28'), dateTo: Carbon::parse('2026-11-28'));

        $this->assertEquals(1050, $stats['delivered_amount']);
        $this->assertSame(3, $stats['delivered_orders_count']);
        $this->assertEquals(750, $stats['online_paid_amount']);
        $this->assertSame(2, $stats['online_paid_orders_count']);
        $this->assertEquals(300, $stats['offline_amount']);
        $this->assertSame(1, $stats['offline_orders_count']);
    }

    public function test_a_delivery_man_day_splits_his_delivered_orders_into_cash_and_prepaid(): void
    {
        $deliveredOn = '2026-12-15 13:00:00';
        foreach ([['cash_on_delivery', 300, 7], [null, 200, 7], ['paymob', 500, 7], ['cash_on_delivery', 999, 8]] as [$paymentMethod, $amount, $deliveryManId]) {
            $orderId = DB::table('orders')->insertGetId(['order_status' => 'delivered', 'payment_method' => $paymentMethod, 'order_amount' => $amount, 'delivery_man_id' => $deliveryManId, 'updated_at' => $deliveredOn]);
            DB::table('order_status_histories')->insert(['order_id' => $orderId, 'status' => 'delivered', 'created_at' => $deliveredOn]);
        }
        $this->createDeliveredOrder(paymentStatus: 'unpaid', amount: 400, deliveredOn: '2026-12-14 13:00:00');

        $summary = app(DeliveryAppStaffService::class)->getDeliveryManDaySummary(deliveryManId: 7, day: Carbon::parse('2026-12-15'));

        $this->assertSame(3, $summary['delivered_count']);
        $this->assertSame(2, $summary['cash_count']);
        $this->assertEquals(500, $summary['cash_amount']);
        $this->assertSame(1, $summary['prepaid_count']);
        $this->assertEquals(500, $summary['prepaid_amount']);
    }

    public function test_orders_paid_online_are_never_cash_in_his_day_or_in_the_stats(): void
    {
        $deliveredOn = '2026-12-31 18:00:00';
        foreach ([['cash_on_delivery', 'unpaid', 800], ['cash_on_delivery', 'paid', 1500], ['offline_payment', 'unpaid', 1300]] as [$paymentMethod, $paymentStatus, $amount]) {
            $orderId = DB::table('orders')->insertGetId(['order_status' => 'delivered', 'payment_method' => $paymentMethod, 'payment_status' => $paymentStatus, 'order_amount' => $amount, 'delivery_man_id' => 7, 'updated_at' => $deliveredOn]);
            DB::table('order_status_histories')->insert(['order_id' => $orderId, 'status' => 'delivered', 'created_at' => $deliveredOn]);
        }
        $day = Carbon::parse('2026-12-31');

        $summary = app(DeliveryAppStaffService::class)->getDeliveryManDaySummary(deliveryManId: 7, day: $day);
        $stats = app(DeliveryAppStaffService::class)->getStats(dateFrom: $day, dateTo: $day);

        $this->assertEquals([1, 800, 2, 2800], [$summary['cash_count'], $summary['cash_amount'], $summary['prepaid_count'], $summary['prepaid_amount']]);
        $this->assertEquals([1, 800, 2, 2800], [$stats['offline_orders_count'], $stats['offline_amount'], $stats['online_paid_orders_count'], $stats['online_paid_amount']]);
        $this->assertEquals([800, 2800], [$stats['delivery_men_cash'][0]['cash_amount'], $stats['delivery_men_cash'][0]['online_amount']]);
    }

    public function test_a_delivery_man_day_counts_orders_assigned_to_him_that_day(): void
    {
        DB::table('orders')->insert([
            ['delivery_man_id' => 7, 'deliveryman_assigned_at' => '2026-12-15 09:00:00', 'created_at' => '2026-12-10 09:00:00'],
            ['delivery_man_id' => 7, 'deliveryman_assigned_at' => null, 'created_at' => '2026-12-15 11:00:00'],
            ['delivery_man_id' => 7, 'deliveryman_assigned_at' => '2026-12-14 09:00:00', 'created_at' => '2026-12-14 08:00:00'],
            ['delivery_man_id' => 8, 'deliveryman_assigned_at' => '2026-12-15 09:00:00', 'created_at' => '2026-12-15 08:00:00'],
        ]);

        $summary = app(DeliveryAppStaffService::class)->getDeliveryManDaySummary(deliveryManId: 7, day: Carbon::parse('2026-12-15'));

        $this->assertSame(2, $summary['assigned_count']);
        $this->assertSame(0, $summary['delivered_count']);
    }

    public function test_split_is_zero_without_delivered_orders(): void
    {
        $stats = app(DeliveryAppStaffService::class)->getStats(dateFrom: Carbon::parse('2026-11-28'), dateTo: Carbon::parse('2026-11-28'));

        $this->assertEquals(0, $stats['delivered_amount']);
        $this->assertEquals(0, $stats['online_paid_amount']);
        $this->assertEquals(0, $stats['offline_amount']);
    }
}
