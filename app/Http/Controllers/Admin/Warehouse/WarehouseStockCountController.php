<?php

namespace App\Http\Controllers\Admin\Warehouse;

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

        return view('admin-views.warehouse.full-count', [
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

        $changedProducts = $this->warehouseStockService->recordFullCount(
            warehouse: Warehouse::findOrFail($request['warehouse_id']),
            countedQuantities: $countedQuantities,
            note: $request['note'],
            adminId: auth('admin')->id(),
        );
        ToastMagic::success(translate('count_saved') . ': ' . $changedProducts . ' ' . translate('products_changed'));
        return redirect()->route('admin.warehouse.stock', ['warehouse_id' => $request['warehouse_id']]);
    }
}
