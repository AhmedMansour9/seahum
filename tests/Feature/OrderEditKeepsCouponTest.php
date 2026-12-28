<?php

namespace Tests\Feature;

use App\Traits\OrderEditManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Editing the products of an order keeps the coupon the customer ordered with.
 */
class OrderEditKeepsCouponTest extends TestCase
{
    use OrderEditManager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('added_by')->default('admin');
            $table->string('coupon_type')->default('discount_on_purchase');
            $table->string('coupon_bearer')->default('inhouse');
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('code');
            $table->date('start_date')->nullable();
            $table->date('expire_date')->nullable();
            $table->decimal('min_purchase')->default(0);
            $table->decimal('max_discount')->default(0);
            $table->decimal('discount')->default(0);
            $table->string('discount_type')->default('amount');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
    }

    public function test_a_guest_keeps_a_coupon_that_expired_and_was_turned_off_after_the_order(): void
    {
        $this->createCoupon(attributes: ['expire_date' => now()->subDay(), 'status' => false]);

        $summary = $this->getCouponSummary(productsAmount: 900, order: ['is_guest' => 1]);

        $this->assertEquals([200, 'CAVIAR200', 'inhouse'], [$summary['discount'], $summary['coupon_code'], $summary['coupon_bearer']]);
    }

    public function test_the_coupon_is_dropped_once_the_new_products_are_below_its_minimum(): void
    {
        $this->createCoupon();

        $this->assertEquals(200, $this->getCouponSummary(productsAmount: 500)['discount']);
        $this->assertEquals(0, $this->getCouponSummary(productsAmount: 499)['discount']);
    }

    public function test_a_percentage_coupon_follows_the_new_products_total_up_to_its_maximum(): void
    {
        $this->createCoupon(attributes: ['discount_type' => 'percentage', 'discount' => 10, 'max_discount' => 100]);

        $this->assertEquals(60, $this->getCouponSummary(productsAmount: 600)['discount']);
        $this->assertEquals(100, $this->getCouponSummary(productsAmount: 5000)['discount']);
    }

    public function test_the_discount_of_a_deleted_coupon_stays_up_to_the_new_products_total(): void
    {
        $this->assertEquals(200, $this->getCouponSummary(productsAmount: 900)['discount']);
        $this->assertEquals(150, $this->getCouponSummary(productsAmount: 150)['discount']);
    }

    public function test_an_order_without_a_coupon_gets_none(): void
    {
        $this->createCoupon();

        foreach ([null, '', '0'] as $couponCode) {
            $summary = $this->getCouponSummary(productsAmount: 900, order: ['coupon_code' => $couponCode, 'discount_amount' => 0]);
            $this->assertEquals([0, null], [$summary['discount'], $summary['coupon_code']]);
        }
    }

    private function createCoupon(array $attributes = []): void
    {
        DB::table('coupons')->insert(['code' => 'CAVIAR200', 'discount' => 200, 'min_purchase' => 500, ...$attributes]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getCouponSummary(float $productsAmount, array $order = []): array
    {
        $order += [
            'is_guest' => 0,
            'seller_is' => 'admin',
            'seller_id' => 1,
            'coupon_code' => 'CAVIAR200',
            'coupon_discount_bearer' => 'inhouse',
            'discount_amount' => 200,
        ];

        return self::calculateTotalCouponAmount(
            order: $order,
            editedOrder: [['price' => $productsAmount, 'discount' => 0, 'qty' => 1]],
            coupon: self::getOrderCoupon(order: $order),
        );
    }
}
