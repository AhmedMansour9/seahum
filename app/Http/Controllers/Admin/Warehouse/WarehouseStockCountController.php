<?php

namespace App\Http\Controllers\Admin\Warehouse;

use App\Exceptions\WarehouseCountOutdatedException;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\WarehouseFullCountRequest;
use App\Models\Warehouse;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseService;
use App\Services\WarehouseStockService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WarehouseStockCountController extends BaseController
{
    public function __construct(
        private readonly WarehouseService      $warehouseService,
        private readonly WarehouseStockService $warehouseStockService,
        private readonly WarehouseOrderService $warehouseOrderService,
    )
    {
    }

    public function index(?Request $request, ?string $type = null): View|RedirectResponse
    {
        $warehouse = $this->warehouseService->resolveWarehouse(warehouseId: $request->get('warehouse_id'));
        if (!$warehouse) {
            return redirect()->route('admin.warehouse.warehouses');
        }

        // Read before the quantities, so a movement in between is reported rather than missed.
        $sheetMovementId = session('outdated_count.last_movement_id') ?? $this->warehouseStockService->getLastMovementId();

        return view('admin-views.warehouse.full-count', [
            'sheetMovementId' => $sheetMovementId,
            'outdatedProductIds' => session('outdated_count.product_ids', []),
            'warehouse' => $warehouse,
            'warehouses' => $this->warehouseService->getWarehouses(),
            'products' => $this->warehouseStockService->getCountSheet(warehouse: $warehouse),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }

    public function save(WarehouseFullCountRequest $request): RedirectResponse
    {
        $countedQuantities = $request->getCountedQuantities();
        if (empty($countedQuantities)) {
            ToastMagic::warning(translate('write_the_counted_quantity_of_at_least_one_product'));
            return back();
        }

        try {
            $changedProducts = $this->warehouseStockService->recordFullCount(
                warehouse: Warehouse::findOrFail($request['warehouse_id']),
                countedQuantities: $countedQuantities,
                note: $request['note'],
                adminId: auth('admin')->id(),
                sheetMovementId: $request->filled('sheet_movement_id') ? $request->integer('sheet_movement_id') : null,
            );
        } catch (WarehouseCountOutdatedException $exception) {
            ToastMagic::warning(translate('count_not_saved_some_products_moved_while_counting'));
            return redirect()->route('admin.warehouse.full-count', ['warehouse_id' => $request['warehouse_id']])
                ->with('outdated_count', ['product_ids' => $exception->productIds, 'last_movement_id' => $exception->lastMovementId]);
        }
        ToastMagic::success(translate('count_saved') . ': ' . $changedProducts . ' ' . translate('products_changed'));
        return redirect()->route('admin.warehouse.stock', ['warehouse_id' => $request['warehouse_id']])
            ->with('saved_count_warehouse_id', (int)$request['warehouse_id']);
    }
}
