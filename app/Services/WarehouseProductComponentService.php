<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\WarehouseProductComponent;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Offers and boxes take their components out of the warehouse instead of themselves.
 */
class WarehouseProductComponentService
{
    public const OFFERS_CATEGORY_SLUG = 'boxes-offers';

    /**
     * Turns ordered quantities into warehouse quantities: an offer becomes its components, any other product stays as it is.
     *
     * @param array<int, float> $orderedQuantities Product id => ordered pieces.
     * @param Collection<int, Collection<int, WarehouseProductComponent>>|null $componentsByProduct Preloaded with getComponentsByProduct().
     * @return array<int, float> Product id => kilograms out of the warehouse.
     */
    public function expandToWarehouseQuantities(array $orderedQuantities, ?Collection $componentsByProduct = null): array
    {
        $componentsByProduct ??= $this->getComponentsByProduct(productIds: array_keys($orderedQuantities));

        $warehouseQuantities = [];
        foreach ($orderedQuantities as $productId => $orderedQuantity) {
            $components = $componentsByProduct->get($productId);
            if (!$components) {
                $warehouseQuantities[$productId] = ($warehouseQuantities[$productId] ?? 0) + $orderedQuantity;
                continue;
            }
            foreach ($components as $component) {
                $warehouseQuantities[$component->component_product_id] = ($warehouseQuantities[$component->component_product_id] ?? 0) + $orderedQuantity * $component->quantity;
            }
        }

        return array_map(fn (float $quantity) => round($quantity, 3), $warehouseQuantities);
    }

    /**
     * @param array<int> $productIds
     * @return Collection<int, Collection<int, WarehouseProductComponent>> Product id => its components.
     */
    public function getComponentsByProduct(array $productIds): Collection
    {
        return WarehouseProductComponent::whereIn('product_id', $productIds)
            ->get(['product_id', 'component_product_id', 'quantity'])
            ->groupBy('product_id')
            ->toBase();
    }

    /**
     * The offers category plus every product that already has components, with their components loaded.
     */
    public function getOfferList(?string $searchValue, bool $onlyUndefined, int|string $dataLimit): LengthAwarePaginator
    {
        $offersCategoryId = $this->getOffersCategoryId();

        return Product::withoutGlobalScopes()
            ->where(function ($query) use ($searchValue, $offersCategoryId) {
                if ($searchValue) {
                    $query->where('name', 'like', "%$searchValue%");
                    return;
                }
                $query->whereIn('id', WarehouseProductComponent::select('product_id'))
                    ->when($offersCategoryId, fn ($query) => $query->orWhere('category_id', $offersCategoryId));
            })
            ->when($onlyUndefined, fn ($query) => $query->whereNotIn('id', WarehouseProductComponent::select('product_id')))
            ->withCount('warehouseComponents')
            ->with(['warehouseComponents.componentProduct:id,name'])
            ->orderBy('name')
            ->paginate($dataLimit, ['id', 'name', 'thumbnail', 'thumbnail_storage_type', 'status'])
            ->appends(['searchValue' => $searchValue, 'undefined' => $onlyUndefined ? 1 : null]);
    }

    public function countUndefinedOffers(): int
    {
        $offersCategoryId = $this->getOffersCategoryId();
        if (!$offersCategoryId) {
            return 0;
        }

        return Product::withoutGlobalScopes()
            ->where('category_id', $offersCategoryId)
            ->whereNotIn('id', WarehouseProductComponent::select('product_id'))
            ->count();
    }

    /**
     * Replaces the components of a product; an empty list makes it a plain warehouse product again.
     *
     * @param array<int, float> $components Component product id => kilograms per ordered piece.
     */
    public function saveComponents(int $productId, array $components): void
    {
        DB::transaction(function () use ($productId, $components) {
            WarehouseProductComponent::where('product_id', $productId)->delete();
            foreach ($components as $componentProductId => $quantity) {
                WarehouseProductComponent::create([
                    'product_id' => $productId,
                    'component_product_id' => $componentProductId,
                    'quantity' => $quantity,
                ]);
            }
        });
    }

    /**
     * Products that carry stock themselves, offered as components.
     *
     * @return Collection<int, Product>
     */
    public function getComponentOptions(): Collection
    {
        return Product::withoutGlobalScopes()
            ->where('product_type', 'physical')
            ->whereNotIn('id', WarehouseProductComponent::select('product_id'))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function getOffersCategoryId(): ?int
    {
        return Category::withoutGlobalScopes()->where('slug', self::OFFERS_CATEGORY_SLUG)->value('id');
    }
}
