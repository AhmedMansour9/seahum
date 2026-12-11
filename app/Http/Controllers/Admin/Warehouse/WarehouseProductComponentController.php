<?php

namespace App\Http\Controllers\Admin\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\WarehouseProductComponentRequest;
use App\Models\Product;
use App\Services\WarehouseOrderService;
use App\Services\WarehouseProductComponentService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WarehouseProductComponentController extends Controller
{
    public function __construct(
        private readonly WarehouseProductComponentService $warehouseProductComponentService,
        private readonly WarehouseOrderService            $warehouseOrderService,
    )
    {
    }

    public function index(Request $request): View
    {
        return view('admin-views.warehouse.components', [
            'offers' => $this->warehouseProductComponentService->getOfferList(
                searchValue: $request->get('searchValue'),
                onlyUndefined: $request->boolean('undefined'),
                dataLimit: getWebConfig(name: 'pagination_limit'),
            ),
            'undefinedOffersCount' => $this->warehouseProductComponentService->countUndefinedOffers(),
            'componentOptions' => $this->warehouseProductComponentService->getComponentOptions(),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }

    public function update(WarehouseProductComponentRequest $request, int $productId): RedirectResponse
    {
        Product::withoutGlobalScopes()->findOrFail($productId);
        $this->warehouseProductComponentService->saveComponents(productId: $productId, components: $request->getComponents());
        ToastMagic::success(translate('offer_components_saved'));
        return back();
    }
}
