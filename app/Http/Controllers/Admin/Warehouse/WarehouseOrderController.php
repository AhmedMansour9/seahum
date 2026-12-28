<?php

namespace App\Http\Controllers\Admin\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\WarehouseReturnRequest;
use App\Models\Order;
use App\Models\WarehouseOrderDispatch;
use App\Services\OrderExchangeService;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WarehouseOrderController extends Controller
{
    public function __construct(
        private readonly WarehouseOrderService $warehouseOrderService,
        private readonly WarehouseService      $warehouseService,
        private readonly OrderExchangeService  $orderExchangeService,
    )
    {
    }

    /**
     * Asked by the order page before an order is moved to packaging by hand.
     */
    public function getMissingGoods(int $orderId): JsonResponse
    {
        return response()->json(['missing_goods' => $this->warehouseOrderService->getMissingGoods(order: Order::findOrFail($orderId))]);
    }

    public function getShortagesView(Request $request): View|RedirectResponse
    {
        $warehouse = $this->warehouseService->resolveWarehouse(warehouseId: $request->get('warehouse_id'));
        if (!$warehouse) {
            return redirect()->route('admin.warehouse.warehouses');
        }

        $items = $this->warehouseOrderService->getShortages(warehouse: $warehouse);
        $showAll = $request->boolean('show_all');

        return view('admin-views.warehouse.shortages', [
            'warehouse' => $warehouse,
            'warehouses' => $this->warehouseService->getWarehouses(),
            'items' => $showAll ? $items : $items->where('shortage', '>', 0)->values(),
            'shortageCount' => $items->where('shortage', '>', 0)->count(),
            'showAll' => $showAll,
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }

    public function getPackingView(Request $request): View|RedirectResponse
    {
        $warehouse = $this->warehouseService->resolveWarehouse(warehouseId: $request->get('warehouse_id'));
        if (!$warehouse) {
            return redirect()->route('admin.warehouse.warehouses');
        }

        return view('admin-views.warehouse.packing', [
            'warehouse' => $warehouse,
            'warehouses' => $this->warehouseService->getWarehouses(),
            'packingOrders' => $this->warehouseOrderService->getPackingList(warehouse: $warehouse),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }

    public function getCourierCustodyView(): View
    {
        return view('admin-views.warehouse.courier-custody', [
            'custodies' => $this->warehouseOrderService->getCourierCustody(),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }

    public function getReturnsView(): View
    {
        return view('admin-views.warehouse.returns', [
            'pendingReturns' => $this->warehouseOrderService->getPendingReturns(),
            'pendingExchangeReturns' => $this->orderExchangeService->getPendingReturns(),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }

    public function confirmReturn(WarehouseReturnRequest $request, int $id): RedirectResponse
    {
        $isConfirmed = $this->warehouseOrderService->confirmReturn(
            dispatch: WarehouseOrderDispatch::findOrFail($id),
            adminId: auth('admin')->id(),
            returnedQuantities: $request->getReturnedQuantities(),
        );
        $isConfirmed
            ? ToastMagic::success(translate('order_goods_returned_to_warehouse'))
            : ToastMagic::error(translate('this_return_was_already_handled'));
        return redirect()->route('admin.warehouse.returns');
    }

    public function markNotReturned(int $id): RedirectResponse
    {
        $isMarked = $this->warehouseOrderService->markNotReturned(dispatch: WarehouseOrderDispatch::findOrFail($id), adminId: auth('admin')->id());
        $isMarked
            ? ToastMagic::success(translate('order_goods_marked_as_not_returned'))
            : ToastMagic::error(translate('this_return_was_already_handled'));
        return redirect()->route('admin.warehouse.returns');
    }

    public function confirmExchangeReturn(WarehouseReturnRequest $request, int $id): RedirectResponse
    {
        $isConfirmed = $this->orderExchangeService->confirmReturn(
            exchangeId: $id,
            adminId: auth('admin')->id(),
            returnedQuantities: $request->getReturnedQuantities(),
        );
        $isConfirmed
            ? ToastMagic::success(translate('order_goods_returned_to_warehouse'))
            : ToastMagic::error(translate('this_return_was_already_handled'));
        return redirect()->route('admin.warehouse.returns');
    }

    public function markExchangeNotReturned(int $id): RedirectResponse
    {
        $isMarked = $this->orderExchangeService->markNotReturned(exchangeId: $id, adminId: auth('admin')->id());
        $isMarked
            ? ToastMagic::success(translate('order_goods_marked_as_not_returned'))
            : ToastMagic::error(translate('this_return_was_already_handled'));
        return redirect()->route('admin.warehouse.returns');
    }
}
