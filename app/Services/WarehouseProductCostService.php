<?php

namespace App\Services;

use App\Models\Product;
use App\Models\WarehouseProductComponent;
use App\Models\WarehouseProductCost;
use App\Models\WarehouseStock;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Product costs are kept apart from stock: staff who add goods never see or set them.
 */
class WarehouseProductCostService
{
    public const MODULE_PERMISSION = 'warehouse_costs';

    /**
     * Share of the selling price taken as the cost of a product nobody typed one for: a 30% profit.
     */
    private const ESTIMATED_COST_PERCENT = 70;

    /**
     * Products that carry stock themselves, with their stock in all warehouses and their cost.
     */
    public function getCostList(?string $searchValue, bool $onlyMissingCost, int|string|null $dataLimit): LengthAwarePaginator
    {
        return $this->getCostableProducts()
            ->when($searchValue, fn ($query) => $query->whereNameLike(searchValue: $searchValue))
            ->when($onlyMissingCost, fn ($query) => $query->whereNull('warehouse_product_costs.id'))
            ->with('warehouseUnit')
            ->select([
                'products.id',
                'products.name',
                'warehouse_product_costs.unit_cost as warehouse_unit_cost',
                'warehouse_product_costs.is_estimated as is_cost_estimated',
                'warehouse_product_costs.updated_at as warehouse_cost_updated_at',
                'warehouse_quantity' => WarehouseStock::selectRaw('COALESCE(SUM(quantity), 0)')->whereColumn('warehouse_stocks.product_id', 'products.id'),
            ])
            ->withLocalizedName()
            ->orderByRaw('warehouse_product_costs.id IS NOT NULL')
            ->orderByRaw('COALESCE(localized_name, products.name)')
            ->paginate((int)$dataLimit ?: 15)
            ->appends(['searchValue' => $searchValue, 'missing' => $onlyMissingCost ? 1 : null]);
    }

    /**
     * @return array{stock_value: float, products_without_cost: int}
     */
    public function getSummary(): array
    {
        $stockInHand = WarehouseStock::where('warehouse_stocks.quantity', '>', 0);

        return [
            'stock_value' => round((float)(clone $stockInHand)
                ->join('warehouse_product_costs', 'warehouse_product_costs.product_id', '=', 'warehouse_stocks.product_id')
                ->sum(DB::raw('warehouse_stocks.quantity * warehouse_product_costs.unit_cost')), 2),
            'products_without_cost' => (clone $stockInHand)
                ->whereNotIn('warehouse_stocks.product_id', WarehouseProductCost::select('product_id'))
                ->distinct()
                ->count('warehouse_stocks.product_id'),
        ];
    }

    /**
     * An empty cost removes it.
     */
    public function setCost(int $productId, ?float $unitCost, ?int $adminId): void
    {
        if ($unitCost === null) {
            WarehouseProductCost::where('product_id', $productId)->delete();
            return;
        }

        WarehouseProductCost::updateOrCreate(['product_id' => $productId], ['unit_cost' => $unitCost, 'is_estimated' => false, 'updated_by' => $adminId]);
    }

    public function countProductsToEstimate(): int
    {
        return $this->getProductsToEstimate()->count();
    }

    /**
     * Gives the products with no cost one from their selling price after its discount; typed costs are never touched.
     */
    public function estimateMissingCosts(): int
    {
        $estimatedCosts = $this->getProductsToEstimate()
            ->get(['products.id', 'products.unit_price', 'products.discount', 'products.discount_type'])
            ->map(function (Product $product): array {
                $sellingPrice = $product->unit_price - getProductDiscount(product: $product, price: $product->unit_price);

                return [
                    'product_id' => $product->id,
                    'unit_cost' => round($sellingPrice * self::ESTIMATED_COST_PERCENT / 100, 2),
                    'is_estimated' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            })
            ->where('unit_cost', '>', 0);

        return WarehouseProductCost::insertOrIgnore($estimatedCosts->values()->all());
    }

    public function countEstimatedCosts(): int
    {
        return WarehouseProductCost::where('is_estimated', true)->count();
    }

    /**
     * Leaves the products with no cost again; typed costs are never touched.
     */
    public function clearEstimatedCosts(): int
    {
        return WarehouseProductCost::where('is_estimated', true)->delete();
    }

    /**
     * @return Builder<Product>
     */
    private function getProductsToEstimate(): Builder
    {
        return $this->getCostableProducts()->whereNull('warehouse_product_costs.id')->where('products.unit_price', '>', 0);
    }

    /**
     * Products that carry stock themselves; offers take the cost of what they are made of.
     *
     * @return Builder<Product>
     */
    private function getCostableProducts(): Builder
    {
        return Product::withoutGlobalScopes()
            ->leftJoin('warehouse_product_costs', 'warehouse_product_costs.product_id', '=', 'products.id')
            ->where('products.product_type', 'physical')
            ->whereNotIn('products.id', WarehouseProductComponent::select('product_id'))
            ->shownInWarehouse();
    }

    public function getUnitCost(int $productId): ?float
    {
        $unitCost = WarehouseProductCost::where('product_id', $productId)->value('unit_cost');

        return $unitCost === null ? null : (float)$unitCost;
    }
}
