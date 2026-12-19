<?php

namespace App\Http\Controllers\Admin\Warehouse;

use App\Contracts\Repositories\WarehouseStockMovementRepositoryInterface;
use App\Enums\Warehouse\WarehouseMovementType;
use App\Enums\Warehouse\WarehouseUnit;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\WarehouseLowStockAlertRequest;
use App\Http\Requests\Admin\WarehouseProductUnitRequest;
use App\Http\Requests\Admin\WarehouseStockAdjustRequest;
use App\Http\Requests\Admin\WarehouseStockInRequest;
use App\Http\Requests\Admin\WarehouseTransferRequest;
use App\Models\Warehouse;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseProductCostService;
use App\Services\WarehouseProductComponentService;
use App\Services\WarehouseService;
use App\Services\WarehouseStockService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WarehouseStockController extends BaseController
{
    public function __construct(
        private readonly WarehouseStockMovementRepositoryInterface $warehouseStockMovementRepo,
        private readonly WarehouseService                          $warehouseService,
        private readonly WarehouseStockService                     $warehouseStockService,
        private readonly WarehouseOrderService                     $warehouseOrderService,
        private readonly WarehouseProductComponentService          $warehouseProductComponentService,
        private readonly WarehouseProductCostService               $warehouseProductCostService,
    )
    {
    }

    public function index(?Request $request, ?string $type = null): View|RedirectResponse
    {
        $warehouse = $this->warehouseService->resolveWarehouse(warehouseId: $request->get('warehouse_id'));
        if (!$warehouse) {
            return redirect()->route('admin.warehouse.warehouses');
        }

        return view('admin-views.warehouse.stock', [
            'warehouse' => $warehouse,
            'warehouses' => $this->warehouseService->getWarehouses(),
            'stocks' => $this->warehouseStockService->getStockList(
                warehouse: $warehouse,
                searchValue: $request->get('searchValue'),
                stockFilter: $request->get('stock_filter'),
                dataLimit: getWebConfig(name: 'pagination_limit'),
            ),
            'summary' => $this->warehouseStockService->getSummary(warehouse: $warehouse),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
            'products' => $this->warehouseProductComponentService->getComponentOptions(),
        ]);
    }

    public function stockIn(WarehouseStockInRequest $request): RedirectResponse
    {
        $warehouse = Warehouse::findOrFail($request['warehouse_id']);
        $this->warehouseStockService->addStock(
            warehouse: $warehouse,
            productId: (int)$request['product_id'],
            quantity: (float)$request['quantity'],
            unitCost: $this->warehouseProductCostService->getUnitCost(productId: (int)$request['product_id']),
            movementDate: $request['movement_date'],
            note: $request['note'],
            adminId: auth('admin')->id(),
        );
        ToastMagic::success(translate('warehouse_stock_added_successfully'));
        return back();
    }

    public function adjust(WarehouseStockAdjustRequest $request): RedirectResponse
    {
        $warehouse = Warehouse::findOrFail($request['warehouse_id']);
        if ($request['adjustment_type'] === WarehouseStockAdjustRequest::ADJUSTMENT_WASTE) {
            $this->warehouseStockService->recordWaste(
                warehouse: $warehouse,
                productId: (int)$request['product_id'],
                quantity: (float)$request['quantity'],
                note: $request['note'],
                adminId: auth('admin')->id(),
            );
        } else {
            $this->warehouseStockService->recordStockCount(
                warehouse: $warehouse,
                productId: (int)$request['product_id'],
                countedQuantity: (float)$request['quantity'],
                note: $request['note'],
                adminId: auth('admin')->id(),
            );
        }
        ToastMagic::success(translate('warehouse_stock_updated_successfully'));
        return back();
    }

    public function transfer(WarehouseTransferRequest $request): RedirectResponse
    {
        $this->warehouseStockService->transfer(
            fromWarehouse: Warehouse::findOrFail($request['warehouse_id']),
            toWarehouse: Warehouse::findOrFail($request['to_warehouse_id']),
            productId: (int)$request['product_id'],
            quantity: (float)$request['quantity'],
            note: $request['note'],
            adminId: auth('admin')->id(),
        );
        ToastMagic::success(translate('goods_transferred'));
        return back();
    }

    public function updateUnit(WarehouseProductUnitRequest $request): RedirectResponse
    {
        $this->warehouseStockService->setUnit(productId: (int)$request['product_id'], unit: WarehouseUnit::from($request['unit']));
        ToastMagic::success(translate('warehouse_unit_updated'));
        return back();
    }

    public function updateLowStockAlert(WarehouseLowStockAlertRequest $request): RedirectResponse
    {
        $this->warehouseStockService->updateLowStockAlert(
            warehouse: Warehouse::findOrFail($request['warehouse_id']),
            productId: (int)$request['product_id'],
            lowStockAlert: (float)$request['low_stock_alert'],
        );
        ToastMagic::success(translate('low_stock_alert_updated_successfully'));
        return back();
    }

    public function getMovementsView(Request $request): View
    {
        $filters = [
            'warehouse_id' => $request->get('warehouse_id'),
            'product_id' => $request->get('product_id'),
            'type' => WarehouseMovementType::tryFrom((string)$request->get('type'))?->value,
            'order_id' => $request->get('order_id'),
        ];

        return view('admin-views.warehouse.movements', [
            'movements' => $this->warehouseStockMovementRepo->getListWhere(
                orderBy: ['id' => 'desc'],
                filters: $filters,
                relations: [
                    'warehouse:id,name',
                    'product' => fn ($query) => $query->select(['products.id', 'products.name'])->withLocalizedName(),
                    'product.warehouseUnit',
                    'admin:id,name',
                ],
                dataLimit: getWebConfig(name: 'pagination_limit'),
            ),
            'filters' => $filters,
            'warehouses' => $this->warehouseService->getWarehouses(),
            'products' => $this->warehouseProductComponentService->getComponentOptions(),
            'movementTypes' => WarehouseMovementType::cases(),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }
}
