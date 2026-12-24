<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\Warehouse\WarehouseUnit;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseService;
use Illuminate\Http\JsonResponse;

/**
 * What the open orders still lack in the main warehouse, for the staff of the delivery man app; same figures as the admin shortages page.
 * Confirmed orders come first: the ones already being packed hold their goods.
 */
class StaffShortagesController extends Controller
{
    public function __construct(
        private readonly WarehouseService      $warehouseService,
        private readonly WarehouseOrderService $warehouseOrderService,
    )
    {
    }

    public function getShortages(): JsonResponse
    {
        $warehouse = $this->warehouseService->resolveWarehouse(warehouseId: null);
        $items = $warehouse
            ? $this->warehouseOrderService->getShortages(warehouse: $warehouse)->where('shortage', '>', 0)->values()
            : collect();
        $orderStatuses = Order::whereIn('id', $items->pluck('order_ids')->flatten()->unique())->pluck('order_status', 'id');

        return response()->json([
            'shortages' => $items->map(fn (array $item) => [
                'product_id' => $item['product_id'],
                'name' => $item['product']?->localized_name ?? $item['product']?->name ?? translate('deleted_product') . ' #' . $item['product_id'],
                'thumbnail_full_url' => $item['product']?->thumbnail_full_url,
                'unit' => WarehouseUnit::ofProduct($item['product'])->value,
                'needed' => $item['needed'],
                'in_stock' => $item['in_stock'],
                'shortage' => $item['shortage'],
                'orders' => collect($item['order_ids'])
                    ->map(fn (int $orderId) => ['id' => $orderId, 'status' => $orderStatuses[$orderId] ?? null])
                    ->sortBy(fn (array $order) => $order['status'] === 'confirmed' ? 0 : 1)
                    ->values(),
            ]),
        ]);
    }
}
