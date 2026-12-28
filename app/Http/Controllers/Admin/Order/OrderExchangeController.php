<?php

namespace App\Http\Controllers\Admin\Order;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderExchangeRequest;
use App\Services\OrderExchangeService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Http\RedirectResponse;

class OrderExchangeController extends Controller
{
    public function __construct(private readonly OrderExchangeService $orderExchangeService)
    {
    }

    public function add(OrderExchangeRequest $request, int $id): RedirectResponse
    {
        $result = $this->orderExchangeService->createExchange(orderId: $id, data: $request->getExchangeData(), adminId: auth('admin')->id());
        if (!$result['status']) {
            ToastMagic::error($result['message']);
            return redirect()->route('admin.orders.details', ['id' => $id])->withInput();
        }

        ToastMagic::success($result['message']);
        return redirect()->route('admin.orders.details', ['id' => $result['order_id']]);
    }
}
