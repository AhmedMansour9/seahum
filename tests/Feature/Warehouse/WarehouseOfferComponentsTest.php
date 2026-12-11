<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\WarehouseOrderDispatch;
use App\Models\WarehouseProductComponent;
use App\Models\WarehouseStock;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseProductComponentService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Offers and boxes take their components out of the warehouse, not themselves.
 */
class WarehouseOfferComponentsTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_an_offer_going_out_takes_its_components_and_a_return_puts_them_back(): void
    {
        $salmon = $this->createProduct('Salmon portion');
        $shrimp = $this->createProduct('Peeled shrimp');
        $duettoBox = $this->createProduct('Duetto box');
        app(WarehouseProductComponentService::class)->saveComponents(productId: $duettoBox, components: [$salmon => 0.4, $shrimp => 0.8]);
        $this->setStock(productId: $salmon, quantity: 5);
        $this->setStock(productId: $shrimp, quantity: 5);
        $order = $this->createOrder(lines: [[$duettoBox, 2], [$shrimp, 1]]);

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->assertSame(4.2, $this->stockOf(productId: $salmon));
        $this->assertSame(2.4, $this->stockOf(productId: $shrimp), 'The box shrimp and the plain shrimp line both leave.');
        $this->assertFalse(WarehouseStock::where('product_id', $duettoBox)->exists(), 'The offer itself has no stock.');

        $this->changeOrderStatus(order: $order, status: 'canceled');
        $dispatch = WarehouseOrderDispatch::where('order_id', $order->id)->sole();
        $this->actingAs($this->createAdmin(), 'admin')->post(route('admin.warehouse.returns.confirm', ['id' => $dispatch->id]));

        $this->assertSame(5.0, $this->stockOf(productId: $salmon));
        $this->assertSame(5.0, $this->stockOf(productId: $shrimp));
    }

    public function test_an_offer_without_components_still_counts_as_one_kg_of_itself(): void
    {
        $familyBox = $this->createProduct('Family box');
        $order = $this->createOrder(lines: [[$familyBox, 2]]);

        $this->changeOrderStatus(order: $order, status: 'out_for_delivery');

        $this->assertSame(-2.0, $this->stockOf(productId: $familyBox));
    }

    public function test_shortages_count_offer_components_together_with_plain_lines(): void
    {
        $shrimp = $this->createProduct('Large shrimp');
        $twoKiloShrimpOffer = $this->createProduct('2 kg shrimp offer');
        app(WarehouseProductComponentService::class)->saveComponents(productId: $twoKiloShrimpOffer, components: [$shrimp => 2]);
        $this->setStock(productId: $shrimp, quantity: 1);
        $offerOrder = $this->createOrder(lines: [[$twoKiloShrimpOffer, 1]]);
        $plainOrder = $this->createOrder(lines: [[$shrimp, 1]]);

        $shortage = app(WarehouseOrderService::class)->getShortages(warehouse: $this->mainWarehouse())->sole();

        $this->assertSame($shrimp, $shortage['product_id']);
        $this->assertSame(3.0, $shortage['needed']);
        $this->assertSame(2.0, $shortage['shortage']);
        $this->assertSame([$offerOrder->id, $plainOrder->id], $shortage['order_ids']);
    }

    public function test_admin_defines_replaces_and_clears_offer_components(): void
    {
        $salmon = $this->createProduct('Salmon portion');
        $shrimp = $this->createProduct('Peeled shrimp');
        $duettoBox = $this->createProduct('Duetto box');
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.warehouse.components.update', ['productId' => $duettoBox]), ['components' => [
                ['product_id' => $salmon, 'quantity' => '0.4'],
                ['product_id' => $shrimp, 'quantity' => '0.8'],
            ]])
            ->assertSessionHasNoErrors();
        $this->actingAs($admin, 'admin')
            ->post(route('admin.warehouse.components.update', ['productId' => $duettoBox]), ['components' => [
                ['product_id' => $shrimp, 'quantity' => '1'],
            ]]);

        $this->assertSame([$shrimp => 1.0], WarehouseProductComponent::where('product_id', $duettoBox)->pluck('quantity', 'component_product_id')->all());

        $this->actingAs($admin, 'admin')->post(route('admin.warehouse.components.update', ['productId' => $duettoBox]), ['components' => []]);

        $this->assertFalse(WarehouseProductComponent::where('product_id', $duettoBox)->exists());
    }

    public function test_an_offer_cannot_contain_itself_or_another_offer(): void
    {
        $shrimp = $this->createProduct('Peeled shrimp');
        $shrimpOffer = $this->createProduct('Shrimp offer');
        $familyBox = $this->createProduct('Family box');
        app(WarehouseProductComponentService::class)->saveComponents(productId: $shrimpOffer, components: [$shrimp => 2]);
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.warehouse.components.update', ['productId' => $familyBox]), ['components' => [
                ['product_id' => $familyBox, 'quantity' => '1'],
                ['product_id' => $shrimpOffer, 'quantity' => '1'],
                ['product_id' => $shrimp, 'quantity' => '0'],
            ]])
            ->assertSessionHasErrors(['components.0.product_id', 'components.1.product_id', 'components.2.quantity']);

        $this->assertFalse(WarehouseProductComponent::where('product_id', $familyBox)->exists());
    }

    public function test_offers_category_products_without_components_are_counted_as_undefined(): void
    {
        $offersCategoryId = DB::table('categories')->insertGetId(['name' => 'Boxes', 'slug' => WarehouseProductComponentService::OFFERS_CATEGORY_SLUG]);
        $shrimp = $this->createProduct('Peeled shrimp');
        $definedOffer = $this->createProduct('Shrimp offer');
        $undefinedOffer = $this->createProduct('Family box');
        DB::table('products')->whereIn('id', [$definedOffer, $undefinedOffer])->update(['category_id' => $offersCategoryId]);
        app(WarehouseProductComponentService::class)->saveComponents(productId: $definedOffer, components: [$shrimp => 2]);

        $this->assertSame(1, app(WarehouseProductComponentService::class)->countUndefinedOffers());
    }

    public function test_products_named_as_offers_count_as_offers_in_any_category(): void
    {
        $this->createProduct('عرض 4 كيلو سموك سالمون');
        $this->createProduct('بوكس سفرة العيلة');
        $this->createProduct('سموك سالمون سلايس');

        $offerService = app(WarehouseProductComponentService::class);

        $this->assertSame(2, $offerService->countUndefinedOffers());
        $this->assertSame(['بوكس سفرة العيلة', 'عرض 4 كيلو سموك سالمون'], collect($offerService->getOfferList(searchValue: null, onlyUndefined: true, dataLimit: 20)->items())->map(fn ($product) => $product->getRawOriginal('name'))->sort()->values()->all());
    }
}
