<?php

namespace Tests\Feature;

use App\Models\OrderDetail;
use App\Models\Product;
use App\Services\OrderEditService;
use Tests\TestCase;

/**
 * An edited order line stores the product without its order history; storing it made lines grow on every
 * edit until MySQL refused the save ("MySQL server has gone away") and staff could no longer edit the order.
 */
class OrderEditProductSnapshotTest extends TestCase
{
    public function test_the_stored_product_leaves_out_its_order_history(): void
    {
        $product = new Product();
        $product->forceFill(['id' => 235, 'name' => 'Salmon', 'unit_price' => 100]);
        $product->setRelation('orderDetails', collect([new OrderDetail(['product_details' => str_repeat('x', 1000)])]));
        $product->setRelation('orderDelivered', collect([new OrderDetail()]));
        $product->setRelation('reviews', collect());
        $product->setRelation('translations', collect());

        $stored = json_decode(json_encode(app(OrderEditService::class)->getProductDetailsSnapshot(product: $product)), true);

        $this->assertSame('Salmon', $stored['name']);
        $this->assertArrayNotHasKey('order_details', $stored);
        $this->assertArrayNotHasKey('order_delivered', $stored);
        $this->assertArrayNotHasKey('reviews', $stored);
    }

    public function test_every_edit_path_stores_the_snapshot(): void
    {
        $service = file_get_contents(app_path('Services/OrderEditService.php'));

        $this->assertSame(2, substr_count($service, "'product_details' => \$this->getProductDetailsSnapshot(product: \$product)"));
        $this->assertStringNotContainsString("'product_details' => \$product->makeHidden(", $service);
    }
}
