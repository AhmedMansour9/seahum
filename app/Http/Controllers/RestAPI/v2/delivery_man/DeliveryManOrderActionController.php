<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\DeliveryManOrderActionService;
use App\Services\OrderContactService;
use App\Utils\Helpers;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Postpone, cancel and note buttons of the delivery man on his own orders.
 */
class DeliveryManOrderActionController extends Controller
{
    private const MAX_POSTPONE_DAYS = 90;

    public function __construct(
        private readonly DeliveryManOrderActionService $deliveryManOrderActionService,
        private readonly OrderContactService           $orderContactService,
    )
    {
    }

    public function postpone(Request $request): JsonResponse
    {
        $today = now(config('order_regions.timezone'));

        return $this->runOnOpenOrder(
            name: 'postpone',
            request: $request,
            rules: [
                'scheduled_for' => [
                    'required',
                    'date_format:Y-m-d',
                    'after:' . $today->toDateString(),
                    'before_or_equal:' . $today->copy()->addDays(self::MAX_POSTPONE_DAYS)->toDateString(),
                ],
                'reason' => 'required|string|max:150',
            ],
            action: fn (Order $order): array => $this->deliveryManOrderActionService->postpone(
                order: $order,
                scheduledFor: $request['scheduled_for'],
                reason: $request['reason'],
            ),
        );
    }

    public function cancel(Request $request): JsonResponse
    {
        return $this->runOnOpenOrder(
            name: 'cancel',
            request: $request,
            rules: [
                'reason' => 'required|string|max:150',
                'details' => 'nullable|string|max:500',
            ],
            action: fn (Order $order): array => $this->deliveryManOrderActionService->cancel(
                order: $order,
                reason: $request['reason'],
                details: $request['details'],
            ),
        );
    }

    public function addNote(Request $request): JsonResponse
    {
        return $this->runOnOpenOrder(
            name: 'note',
            request: $request,
            rules: ['note' => 'required|string|max:500'],
            action: function (Order $order) use ($request): array {
                $this->orderContactService->addDeliveryManNote(orderId: $order['id'], note: $request['note']);

                return ['status' => 1, 'message' => translate('note_saved')];
            },
        );
    }

    /**
     * @param array<string, mixed> $rules
     * @param Closure(Order): array{status: int, message: string} $action
     */
    private function runOnOpenOrder(string $name, Request $request, array $rules, Closure $action): JsonResponse
    {
        if (!$this->deliveryManOrderActionService->isAllowed(action: $name, account: $request['delivery_man'])) {
            return response()->json(['errors' => [['code' => 'action', 'message' => translate('only_the_office_postpones_and_cancels_orders')]]], 403);
        }

        $validator = Validator::make($request->all(), ['order_id' => 'required|integer'] + $rules);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $order = $this->deliveryManOrderActionService->findAssignedOrder(orderId: (int)$request['order_id'], deliveryManId: $request['delivery_man']['id']);
        if (!$order) {
            return response()->json(['errors' => [['code' => 'order_id', 'message' => translate('order_not_found')]]], 404);
        }
        if ($this->deliveryManOrderActionService->isFinished(order: $order)) {
            return response()->json(['errors' => [['code' => 'order_id', 'message' => translate('this_order_is_already_finished')]]], 403);
        }

        return response()->json($action($order));
    }
}
