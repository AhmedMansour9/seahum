<?php

namespace App\Http\Controllers\Admin\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\WarehouseProductCostRequest;
use App\Models\Product;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseProductCostService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WarehouseProductCostController extends Controller
{
    public function __construct(
        private readonly WarehouseProductCostService $warehouseProductCostService,
        private readonly WarehouseOrderService       $warehouseOrderService,
    )
    {
    }

    public function index(Request $request): View
    {
        return view('admin-views.warehouse.costs', [
            'products' => $this->warehouseProductCostService->getCostList(
                searchValue: $request->get('searchValue'),
                onlyMissingCost: $request->boolean('missing'),
                dataLimit: getWebConfig(name: 'pagination_limit'),
            ),
            'summary' => $this->warehouseProductCostService->getSummary(),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }

    public function update(WarehouseProductCostRequest $request, int $productId): RedirectResponse
    {
        Product::withoutGlobalScopes()->findOrFail($productId);
        $this->warehouseProductCostService->setCost(
            productId: $productId,
            unitCost: $request->filled('unit_cost') ? (float)$request->validated('unit_cost') : null,
            adminId: auth('admin')->id(),
        );
        ToastMagic::success(translate('product_cost_saved'));
        return back();
    }
}
