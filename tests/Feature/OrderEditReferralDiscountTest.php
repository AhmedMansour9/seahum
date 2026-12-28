<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Traits\OrderEditManager;
use App\Utils\OrderManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Editing the products of an order takes the friend invitation discount off the saved amount, so it matches the
 * total shown in the order details.
 */
class OrderEditReferralDiscountTest extends TestCase
{
    use OrderEditManager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });
    }

    public function test_the_saved_amount_after_an_edit_matches_the_shown_total(): void
    {
        $editedOrder = $this->editOrder(productsAmount: 700, referralDiscount: 50);

        $this->assertEquals(710, $editedOrder['order_amount']);
        $this->assertEquals(710, $this->getShownTotal(editedOrder: $editedOrder, productsAmount: 700));
    }

    public function test_the_discount_never_goes_over_the_new_products_total(): void
    {
        $editedOrder = $this->editOrder(productsAmount: 30, referralDiscount: 50);

        $this->assertEquals([60, 30], [$editedOrder['order_amount'], $editedOrder['refer_and_earn_discount']]);
        $this->assertEquals(60, $this->getShownTotal(editedOrder: $editedOrder, productsAmount: 30));
    }

    public function test_orders_without_the_discount_are_not_changed(): void
    {
        $this->assertEquals(760, $this->editOrder(productsAmount: 700, referralDiscount: 0)['order_amount']);
    }

    public static function getEditOrderTotalShippingCost(object|array $order = [], object|array $editedOrder = []): float|int
    {
        return 60;
    }

    public static function checkFreeDeliveryOrderAmountArray(object|array $request = [], object|array $order = [], object|array $editedOrder = [], object|array $data = []): array
    {
        return ['status' => 0, 'shipping_cost_saved' => 0, 'responsibility' => null];
    }

    public function calculateEditOrderTaxAmount(object|array $request = [], object|array $order = [], object|array $editedOrder = [], object|array $couponSummary = [], object|array $data = []): array
    {
        return ['total_tax_amount' => 0];
    }

    public static function getTaxSystemType(): array
    {
        return ['SystemTaxVatType' => 'order_wise', 'is_included' => 0];
    }

    /**
     * @return array<string, mixed>
     */
    private function editOrder(float $productsAmount, float $referralDiscount): array
    {
        $order = new Order();
        $order->forceFill([
            'seller_is' => 'admin',
            'seller_id' => 1,
            'payment_method' => 'cash_on_delivery',
            'order_amount' => 500,
            'refer_and_earn_discount' => $referralDiscount,
        ]);
        $order->setRelation('details', collect());

        $product = ['id' => 1, 'current_stock' => 10, 'variation' => '[]'];

        return $this->generateEditOrderSummary(order: $order, editedOrder: [[
            'product_id' => 1,
            'product_details' => json_encode($product),
            'product_type' => 'physical',
            'variant' => '',
            'price' => $productsAmount,
            'discount' => 0,
            'qty' => 1,
        ]])['order_data'];
    }

    private function getShownTotal(array $editedOrder, float $productsAmount): float
    {
        $order = new Order();
        $order->forceFill($editedOrder);
        $order->setRelation('details', collect([['price' => $productsAmount, 'qty' => 1, 'discount' => 0]]));

        return (float)OrderManager::getOrderTotalPriceSummary(order: $order)['totalAmount'];
    }
}
