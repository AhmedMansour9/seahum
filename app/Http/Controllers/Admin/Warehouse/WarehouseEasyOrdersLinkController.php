<?php

namespace App\Http\Controllers\Admin\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\WarehouseEasyOrdersLinkRequest;
use App\Services\WarehouseEasyOrdersLinkService;
use App\Services\WarehouseOrderService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WarehouseEasyOrdersLinkController extends Controller
{
    public function __construct(
        private readonly WarehouseEasyOrdersLinkService $warehouseEasyOrdersLinkService,
        private readonly WarehouseOrderService          $warehouseOrderService,
    )
    {
    }

    public function index(Request $request): View
    {
        return view('admin-views.warehouse.easy-orders-links', [
            'items' => $this->warehouseEasyOrdersLinkService->getItemList(
                searchValue: $request->get('searchValue'),
                onlyUnlinked: $request->boolean('unlinked'),
                dataLimit: getWebConfig(name: 'pagination_limit'),
            ),
            'unlinkedInOpenOrdersCount' => $this->warehouseEasyOrdersLinkService->countUnlinkedInOpenOrders(),
            'productOptions' => $this->warehouseEasyOrdersLinkService->getProductOptions(),
            'pendingReturnsCount' => $this->warehouseOrderService->countPendingReturns(),
        ]);
    }

    public function link(WarehouseEasyOrdersLinkRequest $request): RedirectResponse
    {
        $this->warehouseEasyOrdersLinkService->link(
            itemName: $request->validated('item_name'),
            itemVariant: $request->validated('item_variant'),
            productId: (int)$request->validated('product_id'),
            quantity: (float)$request->validated('quantity'),
        );
        ToastMagic::success(translate('easy_orders_product_linked'));
        return back();
    }

    public function unlink(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'item_name' => 'required|string|max:255',
            'item_variant' => 'nullable|string|max:255',
        ]);
        $this->warehouseEasyOrdersLinkService->unlink(itemName: $validated['item_name'], itemVariant: $validated['item_variant'] ?? null);
        ToastMagic::success(translate('easy_orders_link_removed'));
        return back();
    }
}
