<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\AppPromotionCustomerStatus;
use App\Http\Controllers\Controller;
use App\Models\AppPromotionCustomer;
use App\Services\AppPromotionService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin screen of the delivery man app: customers to tell about the customer app on WhatsApp.
 */
class AppPromotionController extends Controller
{
    public function __construct(private readonly AppPromotionService $appPromotionService)
    {
    }

    public function getCustomers(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tab' => ['nullable', Rule::in(AppPromotionService::TABS)],
            'limit' => 'nullable|integer|min:1|max:100',
            'offset' => 'nullable|integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $customers = $this->appPromotionService->getCustomers(
            tab: $request['tab'] ?? 'today',
            limit: (int)($request['limit'] ?? 20),
            offset: (int)($request['offset'] ?? 1),
        );

        return response()->json([
            ...$this->getSummary(),
            'total_size' => $customers->total(),
            'customers' => collect($customers->items())->map($this->appPromotionService->formatCustomer(...)),
        ]);
    }

    /**
     * Called before WhatsApp opens, so two admins never message the same customer.
     */
    public function markSent(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['customer_id' => 'required|integer']);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $customer = AppPromotionCustomer::find($request['customer_id']);
        if (!$customer || !$this->appPromotionService->markSent(customer: $customer, adminId: $request['delivery_man']['id'])) {
            return response()->json(['errors' => [['code' => 'app_promotion', 'message' => translate('this_customer_can_not_be_messaged_now')]]], 409);
        }

        return $this->respondWithCustomer(customer: $customer->refresh());
    }

    public function updateResult(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|integer|exists:app_promotion_customers,id',
            'status' => ['present', 'nullable', Rule::enum(AppPromotionCustomerStatus::class)],
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $customer = AppPromotionCustomer::findOrFail($request['customer_id']);
        $this->appPromotionService->setResult(
            customer: $customer,
            status: $request['status'] === null ? null : AppPromotionCustomerStatus::from($request['status']),
            adminId: $request['delivery_man']['id'],
        );

        return $this->respondWithCustomer(customer: $customer);
    }

    private function respondWithCustomer(AppPromotionCustomer $customer): JsonResponse
    {
        return response()->json([...$this->getSummary(), 'customer' => $this->appPromotionService->formatCustomer(customer: $customer)]);
    }

    /**
     * @return array{is_running: bool, daily_limit: int, messaged_today: int, counts: array<string, int>}
     */
    private function getSummary(): array
    {
        return [
            'is_running' => $this->appPromotionService->isRunning(),
            'daily_limit' => $this->appPromotionService->getDailyLimit(),
            'messaged_today' => $this->appPromotionService->countMessagedToday(),
            'counts' => $this->appPromotionService->getCounts(),
        ];
    }
}
