<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\WarehouseEasyOrdersLink;
use App\Services\WarehouseEasyOrdersLinkService;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseProductComponentService;
use Tests\TestCase;

/**
 * EasyOrders lines carry only a product name; once linked to a store product they leave the warehouse like website lines.
 */
class WarehouseEasyOrdersLinkTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_a_linked_easy_orders_line_leaves_the_warehouse_and_an_unlinked_one_does_not(): void
    {
        $shrimp = $this->createProduct('Large shrimp');
        $this->setStock(productId: $shrimp, quantity: 10);
        $this->actingAs($this->createAdmin(), 'admin')
            ->post(route('admin.warehouse.easy-orders-links.link'), ['item_name' => 'جمبري جامبو', 'item_variant' => 'الوزن: 2 كيلو', 'product_id' => $shrimp, 'quantity' => 2])
            ->assertSessionHasNoErrors();
        $order = $this->createOrder(lines: [], status: 'processing');
        $this->addEasyOrdersLine(order: $order, itemName: ' جمبري جامبو ', quantity: 3, variant: 'الوزن: 2 كيلو');
        $this->addEasyOrdersLine(order: $order, itemName: 'جمبري جامبو', quantity: 1, variant: 'الوزن: 1 كيلو');

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->assertSame(4.0, $this->stockOf(productId: $shrimp), 'Only the linked 2 kg variant leaves: 3 pieces × 2 kg.');
    }

    public function test_an_easy_orders_item_linked_to_an_offer_counts_the_offer_components_in_shortages(): void
    {
        $salmon = $this->createProduct('Salmon portion');
        $salmonOffer = $this->createProduct('عرض سالمون');
        app(WarehouseProductComponentService::class)->saveComponents(productId: $salmonOffer, components: [$salmon => 2]);
        app(WarehouseEasyOrdersLinkService::class)->link(itemName: 'Salmon offer', itemVariant: null, productId: $salmonOffer, quantity: 1);
        $this->setStock(productId: $salmon, quantity: 1);
        $order = $this->createOrder(lines: []);
        $this->addEasyOrdersLine(order: $order, itemName: 'Salmon offer', quantity: 2);

        $shortages = app(WarehouseOrderService::class)->getShortages(warehouse: $this->mainWarehouse());

        $this->assertSame([['product_id' => $salmon, 'needed' => 4.0, 'shortage' => 3.0, 'order_ids' => [$order->id]]],
            $shortages->map(fn (array $shortage) => array_intersect_key($shortage, array_flip(['product_id', 'needed', 'shortage', 'order_ids'])))->all());
    }

    public function test_the_page_lists_unlinked_items_first_and_counts_those_in_open_orders(): void
    {
        $shrimp = $this->createProduct('Large shrimp');
        app(WarehouseEasyOrdersLinkService::class)->link(itemName: 'Linked shrimp', itemVariant: null, productId: $shrimp, quantity: 1);
        $this->addEasyOrdersLine(order: $this->createOrder(lines: [], status: 'pending'), itemName: 'Linked shrimp', quantity: 1);
        $this->addEasyOrdersLine(order: $this->createOrder(lines: [], status: 'pending'), itemName: 'Squid rings', quantity: 1);
        $this->addEasyOrdersLine(order: $this->createOrder(lines: [], status: 'delivered'), itemName: 'Old crab', quantity: 1);

        $warehouseEasyOrdersLinkService = app(WarehouseEasyOrdersLinkService::class);
        $items = collect($warehouseEasyOrdersLinkService->getItemList(searchValue: null, onlyUnlinked: false, dataLimit: 15)->items());

        $this->assertEqualsCanonicalizing(['Squid rings', 'Old crab'], $items->take(2)->pluck('name')->all(), 'Unlinked items come first.');
        $this->assertSame('Linked shrimp', $items->last()['name']);
        $this->assertSame($shrimp, $items->last()['link']->product_id);
        $this->assertSame(1, $warehouseEasyOrdersLinkService->countUnlinkedInOpenOrders(), 'The delivered order no longer needs its link.');
    }

    public function test_a_link_needs_a_product_and_can_be_removed(): void
    {
        $shrimp = $this->createProduct('Large shrimp');
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.warehouse.easy-orders-links.link'), ['item_name' => 'Squid rings', 'quantity' => 1])
            ->assertSessionHasErrors('product_id');

        $this->post(route('admin.warehouse.easy-orders-links.link'), ['item_name' => 'Squid rings', 'product_id' => $shrimp, 'quantity' => 1]);
        $this->assertSame(1, WarehouseEasyOrdersLink::count());

        $this->post(route('admin.warehouse.easy-orders-links.unlink'), ['item_name' => 'Squid rings']);
        $this->assertSame(0, WarehouseEasyOrdersLink::count());
    }
}
