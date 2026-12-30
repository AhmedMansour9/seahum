<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Http\Controllers\Controller;
use App\Services\QuickExpenseService;
use App\Traits\RespondsToFinanceRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The quick expense sheet of the delivery man app; the expense itself is saved like any other.
 */
class QuickExpenseController extends Controller
{
    use RespondsToFinanceRequests;

    public function __construct(
        private readonly QuickExpenseService $quickExpenseService,
    )
    {
    }

    public function getOverview(Request $request): JsonResponse
    {
        return response()->json([
            ...$this->quickExpenseService->getOverview(accountId: $request['delivery_man']->id),
            'currency' => config('order_whatsapp.currency_label'),
        ]);
    }

    public function addReceipt(Request $request): JsonResponse
    {
        if ($invalidResponse = $this->getInvalidResponse(request: $request, rules: ['image' => 'required|image|mimes:jpg,jpeg,png,webp,heic|max:10240'])) {
            return $invalidResponse;
        }
        $this->quickExpenseService->addReceipt(image: $request->file('image'), accountId: $request['delivery_man']->id);

        return $this->respondSaved();
    }

    public function deleteReceipt(Request $request, int $id): JsonResponse
    {
        $this->quickExpenseService->deleteReceipt(receiptId: $id, accountId: $request['delivery_man']->id);

        return $this->respondSaved();
    }
}
