<?php

namespace App\Http\Controllers\Admin\Warehouse;

use App\Contracts\Repositories\WarehouseRepositoryInterface;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\WarehouseRequest;
use App\Models\Warehouse;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WarehouseController extends BaseController
{
    public function __construct(
        private readonly WarehouseRepositoryInterface $warehouseRepo,
        private readonly WarehouseService             $warehouseService,
        private readonly WarehouseOrderService        $warehouseOrderService,
    )
    {
    }

    public function index(?Request $request, ?string $type = null): View
    {
        return view('admin-views.warehouse.warehouses', [
            'warehouses' => $this->warehouseRepo->getList(orderBy: ['is_main' => 'desc', 'id' => 'asc'], relations: [], dataLimit: 'all')->loadCount(['stocks', 'deliveryMen']),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }

    public function add(WarehouseRequest $request): RedirectResponse
    {
        $this->warehouseService->save(warehouse: null, name: $request['name'], isMain: $request->boolean('is_main'));
        ToastMagic::success(translate('warehouse_added_successfully'));
        return redirect()->route('admin.warehouse.warehouses');
    }

    public function update(WarehouseRequest $request, int $id): RedirectResponse
    {
        $this->warehouseService->save(warehouse: Warehouse::findOrFail($id), name: $request['name'], isMain: $request->boolean('is_main'));
        ToastMagic::success(translate('warehouse_updated_successfully'));
        return redirect()->route('admin.warehouse.warehouses');
    }
}
