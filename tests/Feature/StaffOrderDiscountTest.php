<?php

namespace Tests\Feature;

use App\Services\DeliveryAppStaffOrderCreateService;
use App\Traits\OrderEditManager;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * A discount typed by staff when creating an order is stored as a flat extra discount and survives product edits.
 */
class StaffOrderDiscountTest extends TestCase
{
    public function test_create_order_accepts_a_discount_but_not_a_negative_one(): void
    {
        $rules = ['discount' => DeliveryAppStaffOrderCreateService::getValidationRules()['discount']];

        $this->assertTrue(Validator::make(['discount' => 50], $rules)->passes());
        $this->assertTrue(Validator::make([], $rules)->passes());
        $this->assertTrue(Validator::make(['discount' => -1], $rules)->fails());
    }

    public function test_a_flat_discount_is_kept_on_product_edits_up_to_the_new_products_total(): void
    {
        $order = ['extra_discount_type' => 'amount', 'extra_discount' => 100];

        $this->assertSame(100.0, OrderEditManager::getKeptExtraDiscount(order: $order, productsAmount: 750));
        $this->assertSame(60.0, OrderEditManager::getKeptExtraDiscount(order: $order, productsAmount: 60));
    }

    public function test_free_shipping_and_percent_discounts_are_not_kept_on_product_edits(): void
    {
        $this->assertSame(0.0, OrderEditManager::getKeptExtraDiscount(order: ['extra_discount_type' => 'free_shipping_over_order_amount', 'extra_discount' => 60], productsAmount: 750));
        $this->assertSame(0.0, OrderEditManager::getKeptExtraDiscount(order: ['extra_discount_type' => null, 'extra_discount' => 0], productsAmount: 750));
    }
}
