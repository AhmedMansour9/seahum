<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Models\WarehouseEasyOrdersLink;
use App\Services\WarehouseEasyOrdersLinkService;
use App\Services\WarehouseProductComponentService;
use App\Services\WarehouseProductCostService;
use App\Services\WarehouseStockService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Hidden copies of a product stay out of the warehouse screens; hidden packs an offer takes out, or that still hold stock, stay in.
 */
class WarehouseActiveProductsTest extends TestCase
{
    use InteractsWithWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ActivationCheckMiddleware::class);
        $this->createWarehouseTables();
    }

    public function test_warehouse_screens_list_active_products_and_only_the_hidden_ones_still_in_use(): void
    {
        $sushiVinegar = $this->createProduct('Sushi vinegar');
        $hiddenVinegarCopy = $this->createProduct('Sushi vinegar copy');
        $hiddenSalmonPack = $this->createProduct('Salmon pack 50 g');
        $hiddenShrimpWithStock = $this->createProduct('Old shrimp');
        $salmonOffer = $this->createProduct('Salmon offer');
        $hiddenOffer = $this->createProduct('Old offer');
        DB::table('products')->whereIn('id', [$hiddenVinegarCopy, $hiddenSalmonPack, $hiddenShrimpWithStock, $hiddenOffer])->update(['status' => 0]);
        $this->setStock(productId: $hiddenShrimpWithStock, quantity: 2);
        app(WarehouseProductComponentService::class)->saveComponents(productId: $salmonOffer, components: [$hiddenSalmonPack => 30]);
        $expectedProducts = [$sushiVinegar, $hiddenSalmonPack, $hiddenShrimpWithStock, $hiddenOffer];

        $stockList = collect(app(WarehouseStockService::class)->getStockList(warehouse: $this->mainWarehouse())->items())->pluck('id')->all();
        $costList = collect(app(WarehouseProductCostService::class)->getCostList(searchValue: null, onlyMissingCost: false, dataLimit: 50)->items())->pluck('id')->all();
        $componentOptions = app(WarehouseProductComponentService::class)->getComponentOptions()->pluck('id')->all();
        $easyOrdersOptions = app(WarehouseEasyOrdersLinkService::class)->getProductOptions()->pluck('id')->all();

        $this->assertEqualsCanonicalizing(array_diff($expectedProducts, [$hiddenOffer]), $stockList);
        $this->assertEqualsCanonicalizing(array_diff($expectedProducts, [$hiddenOffer]), $costList);
        $this->assertEqualsCanonicalizing(array_diff($expectedProducts, [$hiddenOffer]), $componentOptions);
        $this->assertEqualsCanonicalizing([...array_diff($expectedProducts, [$hiddenOffer]), $salmonOffer], $easyOrdersOptions);
    }

    public function test_a_hidden_product_an_easy_orders_item_takes_out_is_on_the_count_sheet_before_it_has_stock(): void
    {
        $hiddenSalmonSide = $this->createProduct('Salmon side 2 kg');
        DB::table('products')->where('id', $hiddenSalmonSide)->update(['status' => 0]);
        $stockService = app(WarehouseStockService::class);
        $this->assertSame([], $stockService->getCountSheet(warehouse: $this->mainWarehouse())->pluck('id')->all());

        WarehouseEasyOrdersLink::create(['item_key' => 'side', 'item_name' => 'Side 2 kg', 'product_id' => $hiddenSalmonSide, 'quantity' => 1]);

        $this->assertSame([$hiddenSalmonSide], $stockService->getCountSheet(warehouse: $this->mainWarehouse())->pluck('id')->all());
    }

    public function test_hidden_offers_leave_the_offer_components_page(): void
    {
        $this->createProduct('عرض جمبري');
        $hiddenOffer = $this->createProduct('عرض قديم');
        DB::table('products')->where('id', $hiddenOffer)->update(['status' => 0]);
        $componentService = app(WarehouseProductComponentService::class);

        $offers = collect($componentService->getOfferList(searchValue: null, onlyUndefined: false, dataLimit: 50)->items())->pluck('name')->all();

        $this->assertSame(['عرض جمبري'], $offers);
        $this->assertSame(1, $componentService->countUndefinedOffers());
    }
}
