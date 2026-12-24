<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\Warehouse\WarehouseUnit;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseService;
use App\Services\WarehouseStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The main warehouse for the staff of the delivery man app; same figures as the admin shortages and stock pages.
 */
class StaffWarehouseController extends Controller
{
    public function __construct(
        private readonly WarehouseService      $warehouseService,
        private readonly WarehouseOrderService $warehouseOrderService,
        private readonly WarehouseStockService $warehouseStockService,
    )
    {
    }

    /**
     * What the open orders still lack. With `by_region` the confirmed governorate orders are listed apart,
     * and `with_unconfirmed` adds the governorate orders still waiting for confirmation.
     * App versions that do not send them keep getting what they know how to show.
     */
    public function getShortages(Request $request): JsonResponse
    {
        $warehouse = $this->warehouseService->resolveWarehouse(warehouseId: null);
        if (!$request->boolean('by_region')) {
            return response()->json([
                'shortages' => $this->formatShortages(items: $warehouse ? $this->warehouseOrderService->getShortages(warehouse: $warehouse) : collect()),
            ]);
        }
        $shortagesByRegion = $warehouse
            ? $this->warehouseOrderService->getShortagesByRegion(warehouse: $warehouse, withUnconfirmedGovernorateOrders: $request->boolean('with_unconfirmed'))
            : ['greater_cairo' => collect(), 'governorates' => collect()];

        return response()->json([
            'shortages' => $this->formatShortages(items: $shortagesByRegion['greater_cairo']),
            'governorate_shortages' => $this->formatShortages(items: $shortagesByRegion['governorates']),
        ]);
    }

    public function getAvailableStock(): JsonResponse
    {
        $warehouse = $this->warehouseService->resolveWarehouse(warehouseId: null);
        $products = $warehouse ? $this->warehouseStockService->getAvailableProducts(warehouse: $warehouse) : collect();

        return response()->json([
            'products' => $products->toBase()->map(fn (Product $product) => [
                'product_id' => $product->id,
                'name' => $product->localized_name ?? $product->name,
                'thumbnail_full_url' => $product->thumbnail_full_url,
                'unit' => $product->warehouse_unit,
                'quantity' => (float)$product->warehouse_quantity,
            ])->sortBy('name')->values(),
        ]);
    }

    /**
     * Asked before an order is moved to packaging by hand.
     */
    public function getMissingGoods(Request $request): JsonResponse
    {
        $order = Order::find($request->integer('order_id'));
        if (!$order) {
            return response()->json(['message' => translate('order_not_found')], 404);
        }

        return response()->json(['missing_goods' => $this->warehouseOrderService->getMissingGoods(order: $order)]);
    }

    /**
     * Only the products that are short. Confirmed orders come first: the ones already being packed hold their goods.
     */
    private function formatShortages(Collection $items): Collection
    {
        $items = $items->where('shortage', '>', 0)->values();
        $orderStatuses = Order::whereIn('id', $items->pluck('order_ids')->flatten()->unique())->pluck('order_status', 'id');

        return $items->map(fn (array $item) => [
            'product_id' => $item['product_id'],
            'name' => $item['product']?->localized_name ?? $item['product']?->name ?? translate('deleted_product') . ' #' . $item['product_id'],
            'thumbnail_full_url' => $item['product']?->thumbnail_full_url,
            'unit' => WarehouseUnit::ofProduct($item['product'])->value,
            'needed' => $item['needed'],
            'in_stock' => $item['in_stock'],
            'shortage' => $item['shortage'],
            'unconfirmed_shortage' => $item['unconfirmed_shortage'] ?? 0,
            'orders' => collect($item['order_ids'])
                ->map(fn (int $orderId) => ['id' => $orderId, 'status' => $orderStatuses[$orderId] ?? null])
                ->sortBy(fn (array $order) => $order['status'] === 'confirmed' ? 0 : 1)
                ->values(),
        ]);
    }
}
