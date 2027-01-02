<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\DeliveryManAppRole;
use App\Http\Controllers\Controller;
use App\Models\DeliveryMan;
use App\Services\DeliveryManRouteService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The day's route of a delivery man: his own for himself, anyone's for the staff.
 */
class DeliveryManRouteController extends Controller
{
    public function __construct(private readonly DeliveryManRouteService $deliveryManRouteService)
    {
    }

    public function getRoute(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'delivery_man_id' => $this->isStaff(request: $request) ? 'required|integer' : 'nullable',
            'ignore_arrangement' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $deliveryMan = $this->getDeliveryMan(request: $request);
        if (!$deliveryMan) {
            return $this->deliveryManNotFoundResponse();
        }

        return response()->json([
            'delivery_man' => ['id' => $deliveryMan['id'], 'name' => trim($deliveryMan['f_name'] . ' ' . $deliveryMan['l_name'])],
            ...$this->deliveryManRouteService->getRoute(
                deliveryManId: $deliveryMan['id'],
                ignoreArrangement: $request->boolean('ignore_arrangement'),
                hidesStart: $this->isStaff(request: $request),
            ),
        ]);
    }

    public function arrangeStops(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'delivery_man_id' => $this->isStaff(request: $request) ? 'required|integer' : 'nullable',
            'order_ids' => 'present|array|max:300',
            'order_ids.*' => 'integer|distinct',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $deliveryMan = $this->getDeliveryMan(request: $request);
        if (!$deliveryMan) {
            return $this->deliveryManNotFoundResponse();
        }

        $isSaved = $this->deliveryManRouteService->arrangeStops(deliveryManId: $deliveryMan['id'], orderIds: array_map('intval', $request['order_ids']));
        if (!$isSaved) {
            return response()->json(['errors' => [['code' => 'order_ids', 'message' => translate('the_orders_of_the_route_changed_refresh_and_arrange_again')]]], 403);
        }

        return response()->json(['status' => 1, 'message' => translate('successfully_updated')]);
    }

    private function getDeliveryMan(Request $request): ?DeliveryMan
    {
        return $this->isStaff(request: $request)
            ? DeliveryMan::where(['id' => $request['delivery_man_id'], 'seller_id' => 0, 'app_role' => DeliveryManAppRole::DeliveryMan->value])->first()
            : $request['delivery_man'];
    }

    private function isStaff(Request $request): bool
    {
        return $request['delivery_man']->app_role->isStaff();
    }

    private function deliveryManNotFoundResponse(): JsonResponse
    {
        return response()->json(['errors' => [['code' => 'delivery_man', 'message' => translate('not_found')]]], 404);
    }
}
