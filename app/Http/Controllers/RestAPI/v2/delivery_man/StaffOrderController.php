<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\DeliveryManAppRole;
use App\Enums\OrderSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\StaffOrderExchangeRequest;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Services\DeliveryAppOrderStatusService;
use App\Services\DeliveryAppStaffOrderCreateService;
use App\Services\DeliveryAppStaffOrderEditService;
use App\Services\DeliveryAppStaffService;
use App\Services\DeliveryManAssignmentService;
use App\Services\DeliveryManLocationService;
use App\Services\DeliveryManRouteService;
use App\Services\EasyOrdersOrderEditService;
use App\Services\EasyOrdersWebhookService;
use App\Services\OrderContactService;
use App\Services\OrderDeliveryPeriodService;
use App\Services\OrderExchangeService;
use App\Services\OrderInvoicePdfService;
use App\Services\OrderMapLocationService;
use App\Services\OrderPaymentProofService;
use App\Services\OrderStatusUpdateService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Order screens for admin and customer service accounts of the delivery man app.
 */
class StaffOrderController extends Controller
{
    public function __construct(
        private readonly DeliveryAppStaffService $deliveryAppStaffService,
        private readonly OrderStatusUpdateService $orderStatusUpdateService,
        private readonly EasyOrdersWebhookService $easyOrdersWebhookService,
        private readonly DeliveryManAssignmentService $deliveryManAssignmentService,
        private readonly OrderPaymentProofService $orderPaymentProofService,
        private readonly DeliveryAppOrderStatusService $deliveryAppOrderStatusService,
        private readonly OrderContactService $orderContactService,
        private readonly OrderDeliveryPeriodService $orderDeliveryPeriodService,
        private readonly DeliveryManLocationService $deliveryManLocationService,
        private readonly DeliveryManRouteService $deliveryManRouteService,
        private readonly OrderMapLocationService $orderMapLocationService,
    ) {}

    /**
     * Admin view of one delivery man's all-day track: current location, today's path and distance travelled.
     */
    public function getDeliveryManLocation(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'delivery_man_id' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $deliveryMan = DeliveryMan::query()->find((int) $request['delivery_man_id']);
        if (! $deliveryMan) {
            return response()->json(['errors' => [['code' => 'delivery_man', 'message' => translate('not_found')]]], 404);
        }

        $track = $this->deliveryManLocationService->getTodayTrack($deliveryMan->id);
        $track['delivery_man'] = [
            'id' => $deliveryMan->id,
            'name' => trim($deliveryMan->f_name.' '.$deliveryMan->l_name),
            'is_online' => (int) $deliveryMan->is_online === 1,
        ];

        return response()->json($track, 200);
    }

    public function getOrders(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => ['nullable', Rule::in(getOrderStatusList())],
            'order_source' => ['nullable', Rule::in(array_column(OrderSource::cases(), 'value'))],
            'date_type' => 'nullable|in:today',
            'postponed' => 'nullable|boolean',
            'governorates' => 'nullable|boolean',
            'governorate' => 'nullable|string|max:100',
            'area' => 'nullable|string|max:100',
            'packing_warehouse' => ['nullable', Rule::in(array_keys(config('order_regions.packing_warehouses')))],
            'delivery_period' => OrderDeliveryPeriodService::VALIDATION_RULE,
            'delivery_man_id' => 'nullable|integer',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
            'search' => 'nullable|string|max:100',
            'limit' => 'nullable|integer|min:1|max:100',
            'offset' => 'nullable|integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $limit = (int) ($request['limit'] ?? 20);
        $offset = (int) ($request['offset'] ?? 1);
        $filters = $request->only(['status', 'search', 'order_source', 'date_type', 'delivery_man_id', 'date_from', 'date_to', 'postponed', 'governorates', 'governorate', 'area', 'packing_warehouse', 'delivery_period']);
        $routeOrderIds = empty($filters['delivery_man_id'])
            ? []
            : $this->deliveryManRouteService->getStopIds(deliveryManId: (int) $filters['delivery_man_id'], isFirstPage: $offset === 1);
        $orders = $this->deliveryAppStaffService->getOrders(filters: $filters, limit: $limit, offset: $offset, routeOrderIds: $routeOrderIds);

        return response()->json([
            'total_size' => $orders->total(),
            'limit' => $limit,
            'offset' => $offset,
            'status_counts' => $this->deliveryAppStaffService->getStatusCounts(filters: $filters),
            'postponed_count' => $this->deliveryAppStaffService->getPostponedCount(filters: $filters),
            'governorates_count' => $this->deliveryAppStaffService->getGovernoratesCount(filters: $filters),
            'region_counts' => $this->deliveryAppStaffService->getRegionCounts(filters: $filters),
            'packing_warehouse_counts' => (object) $this->deliveryAppStaffService->getPackingWarehouseCounts(filters: $filters),
            'delivery_period_counts' => $this->deliveryAppStaffService->getDeliveryPeriodCounts(filters: $filters),
            'orders' => $this->deliveryAppStaffService->formatOrderList(orders: $orders->getCollection()),
        ]);
    }

    public function getOrderDetails(Request $request): JsonResponse
    {
        $staff = $request['delivery_man'];
        $order = $this->deliveryAppStaffService->getOrderDetails(
            orderId: (int) $request['order_id'],
            deliveryManId: $staff->app_role->isStaff() ? null : $staff['id'],
        );
        if (! $order) {
            return $this->orderNotFoundResponse();
        }

        return response()->json($order);
    }

    /**
     * The order invoice as a PDF, for staff and the order's own delivery man to send to the customer.
     */
    public function getOrderInvoice(Request $request, OrderInvoicePdfService $orderInvoicePdfService): Response|JsonResponse
    {
        $staff = $request['delivery_man'];
        $order = Order::where(['id' => (int) $request['order_id'], 'order_type' => 'default_type'])
            ->when(! $staff->app_role->isStaff(), fn ($query) => $query->where('delivery_man_id', $staff['id']))
            ->first();
        if (! $order) {
            return $this->orderNotFoundResponse();
        }

        return response($orderInvoicePdfService->renderInvoicePdf(order: $order), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$orderInvoicePdfService->getInvoiceFileName(order: $order).'"',
        ]);
    }

    public function updateGovernorate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'governorate' => ['nullable', Rule::in(Order::getAssignableGovernorates())],
            'area' => ['nullable', Rule::in(Order::getGovernorateAreas(governorate: $request['governorate']))],
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        if (! Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])->exists()) {
            return $this->orderNotFoundResponse();
        }

        $this->deliveryAppStaffService->updateGovernorate(orderId: $request['order_id'], governorate: $request['governorate'], area: $request['area']);

        return response()->json(['status' => 1, 'message' => translate('successfully_updated')]);
    }

    public function updateOrderRanks(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_ids' => 'present|array|max:300',
            'order_ids.*' => 'integer|distinct',
            'removed_order_ids' => 'nullable|array|max:300',
            'removed_order_ids.*' => 'integer',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $this->deliveryAppStaffService->updateManualRanks(
            orderedIds: array_map('intval', $request['order_ids']),
            removedIds: array_map('intval', $request['removed_order_ids'] ?? []),
        );

        return response()->json(['status' => 1, 'message' => translate('successfully_updated')]);
    }

    public function updateScheduledFor(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'scheduled_for' => 'nullable|date_format:Y-m-d',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        if (! Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])->exists()) {
            return $this->orderNotFoundResponse();
        }

        $this->deliveryAppStaffService->updateScheduledFor(orderId: $request['order_id'], scheduledFor: $request['scheduled_for']);

        return response()->json(['status' => 1, 'message' => translate('successfully_updated')]);
    }

    public function updateLocationLink(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'location_link' => 'required|url|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $order = Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])
            ->whereIn('order_status', Order::OPEN_ORDER_STATUSES)
            ->first();
        if (! $order) {
            return $this->orderNotFoundResponse();
        }

        if (! $this->orderMapLocationService->saveLink(order: $order, link: trim($request['location_link']))) {
            return response()->json(['errors' => [['code' => 'location_link', 'message' => translate('this_link_does_not_open_a_location')]]], 403);
        }

        return response()->json(['status' => 1, 'message' => translate('successfully_updated')]);
    }

    public function updateDeliveryPeriod(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'delivery_period' => OrderDeliveryPeriodService::VALIDATION_RULE,
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        if (! Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])->exists()) {
            return $this->orderNotFoundResponse();
        }

        $this->orderDeliveryPeriodService->update(orderId: $request['order_id'], deliveryPeriod: $request['delivery_period']);

        return response()->json(['status' => 1, 'message' => translate('successfully_updated')]);
    }

    public function updateOrderStatus(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'status' => ['required', Rule::in(getOrderStatusList())],
            'cancel_reason' => 'nullable|string|max:150',
            'delivery_period' => OrderDeliveryPeriodService::VALIDATION_RULE,
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $order = Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])->first();
        if (! $order) {
            return $this->orderNotFoundResponse();
        }

        $staff = $request['delivery_man'];
        $allowedStatuses = $staff->app_role->getAllowedOrderStatuses();
        if ($allowedStatuses !== null && ! in_array($request['status'], $allowedStatuses, true)) {
            return response()->json(['status' => 0, 'message' => translate('your_role_cannot_set_this_order_status')], 403);
        }

        $statusResult = $this->deliveryAppOrderStatusService->changeStatus(order: $order, status: $request['status'], deliveryManId: $staff['id'], cancelReason: $request['cancel_reason']);
        if ($statusResult['status']) {
            $this->orderDeliveryPeriodService->saveOnStatusChange(orderId: $order['id'], status: $request['status'], deliveryPeriod: $request['delivery_period']);
        }

        return response()->json($statusResult);
    }

    /**
     * Customer service logs what happened when reaching the customer; confirming, postponing and canceling also update the order.
     */
    public function recordCustomerContact(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'result' => ['required', Rule::in(config('order_contact.results'))],
            'note' => 'nullable|string|max:500',
            'scheduled_for' => 'required_if:result,postponed|nullable|date_format:Y-m-d',
            'cancel_reason' => 'required_if:result,cancel_requested|nullable|string|max:150',
            'delivery_period' => OrderDeliveryPeriodService::VALIDATION_RULE,
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $order = Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])->first();
        if (! $order) {
            return $this->orderNotFoundResponse();
        }

        $statusResult = match ($request['result']) {
            'confirmed' => $order['order_status'] === 'pending'
                ? $this->deliveryAppOrderStatusService->changeStatus(order: $order, status: 'confirmed', deliveryManId: $request['delivery_man']['id'])
                : ['status' => 1],
            'cancel_requested' => $this->deliveryAppOrderStatusService->changeStatus(order: $order, status: 'canceled', deliveryManId: $request['delivery_man']['id'], cancelReason: $request['cancel_reason']),
            default => ['status' => 1],
        };
        if (! $statusResult['status']) {
            return response()->json($statusResult);
        }

        if ($request['result'] === 'postponed') {
            $this->deliveryAppStaffService->updateScheduledFor(orderId: $order['id'], scheduledFor: $request['scheduled_for']);
        }
        $this->orderDeliveryPeriodService->saveOnStatusChange(orderId: $order['id'], status: $request['result'], deliveryPeriod: $request['delivery_period']);
        $this->orderContactService->record(orderId: $order['id'], result: $request['result'], note: $request['note']);

        return response()->json(['status' => 1, 'message' => translate('successfully_updated')]);
    }

    public function getOrderActivity(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['order_id' => 'required|integer']);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        if (! Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])->exists()) {
            return $this->orderNotFoundResponse();
        }

        return response()->json(['activity' => $this->orderContactService->getTimeline(orderId: (int) $request['order_id'])]);
    }

    public function updateEasyOrdersOrder(Request $request, EasyOrdersOrderEditService $easyOrdersOrderEditService): JsonResponse
    {
        $validator = Validator::make($request->all(), ['order_id' => 'required|integer'] + EasyOrdersOrderEditService::getValidationRules());
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $result = $easyOrdersOrderEditService->updateOrder(orderId: $request['order_id'], data: $validator->validated());
        if (! $result['status']) {
            return response()->json(['errors' => [['code' => 'order_id', 'message' => $result['message']]]], 403);
        }

        return response()->json(['status' => 1, 'message' => $result['message']]);
    }

    public function createOrder(Request $request, DeliveryAppStaffOrderCreateService $deliveryAppStaffOrderCreateService): JsonResponse
    {
        $validator = Validator::make($request->all(), DeliveryAppStaffOrderCreateService::getValidationRules());
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $result = $deliveryAppStaffOrderCreateService->createOrder(data: $validator->validated(), staff: $request['delivery_man']);
        if (! $result['status']) {
            return response()->json(['errors' => [['code' => 'products', 'message' => $result['message']]]], 403);
        }

        return response()->json(['status' => 1, 'message' => $result['message'], 'order_id' => $result['order_id']]);
    }

    public function getEditProducts(Request $request, DeliveryAppStaffOrderEditService $deliveryAppStaffOrderEditService): JsonResponse
    {
        $validator = Validator::make($request->all(), ['search' => 'nullable|string|max:100']);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        return response()->json($deliveryAppStaffOrderEditService->searchProducts(search: $request['search']));
    }

    public function previewOrderEdit(Request $request, DeliveryAppStaffOrderEditService $deliveryAppStaffOrderEditService): JsonResponse
    {
        $validator = Validator::make($request->all(), ['order_id' => 'required|integer'] + DeliveryAppStaffOrderEditService::getProductsValidationRules());
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $result = $deliveryAppStaffOrderEditService->previewProducts(
            orderId: $request['order_id'],
            products: $request['products'],
            staff: $request['delivery_man'],
            shippingCost: $request['shipping_cost'],
        );

        return $this->orderEditResponse(result: $result);
    }

    public function updateOrder(Request $request, DeliveryAppStaffOrderEditService $deliveryAppStaffOrderEditService): JsonResponse
    {
        $validator = Validator::make($request->all(), DeliveryAppStaffOrderEditService::getValidationRules());
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $result = $deliveryAppStaffOrderEditService->updateOrder(
            orderId: $request['order_id'],
            data: $validator->validated(),
            staff: $request['delivery_man'],
        );

        return $this->orderEditResponse(result: $result);
    }

    public function updatePaymentStatus(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'payment_status' => 'required|in:paid,unpaid',
            'payment_proof' => 'nullable|image|mimes:jpg,jpeg,png,webp,heic|max:10240',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $order = Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])->first();
        if (! $order) {
            return $this->orderNotFoundResponse();
        }

        $staff = $request['delivery_man'];
        $isMarkingPaid = $request['payment_status'] === 'paid' && $order['payment_status'] !== 'paid';
        if ($isMarkingPaid && $staff->app_role !== DeliveryManAppRole::Admin && ! $request->hasFile('payment_proof')) {
            return response()->json(['message' => translate('please_upload_the_transfer_screenshot')], 403);
        }

        if ($isMarkingPaid && $request->hasFile('payment_proof')) {
            $this->orderPaymentProofService->store(
                orderId: $order['id'],
                image: $request->file('payment_proof'),
                uploadedByType: 'staff',
                uploadedById: $staff['id'] ?? null,
                uploadedByName: trim(($staff['f_name'] ?? '').' '.($staff['l_name'] ?? '')),
            );
        }

        if ($order['order_source'] === OrderSource::EasyOrders) {
            $this->easyOrdersWebhookService->updateAdminOrderPaymentStatus(orderId: $order['id'], paymentStatus: $request['payment_status']);

            return response()->json(['status' => 1, 'message' => translate('status_change_successfully')]);
        }

        return response()->json($this->orderStatusUpdateService->updatePaymentStatus(
            orderId: $order['id'],
            paymentStatus: $request['payment_status'],
        ));
    }

    public function assignDeliveryMan(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'delivery_man_id' => 'present|nullable|integer',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $order = Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])->first();
        if (! $order) {
            return $this->orderNotFoundResponse();
        }

        if (blank($request['delivery_man_id'])) {
            if ($order['order_status'] === 'delivered') {
                return response()->json(['errors' => [['code' => 'order', 'message' => translate('This_order_can_no_longer_be_edited')]]], 403);
            }
            $this->deliveryManAssignmentService->unassignDeliveryMan(orderId: $order['id']);

            return response()->json(['status' => 1, 'message' => translate('Delivery_man_removed_successfully')]);
        }

        if (! $this->deliveryAppStaffService->isAssignableDeliveryMan(deliveryManId: $request['delivery_man_id'])) {
            return response()->json([
                'errors' => [['code' => 'delivery_man_id', 'message' => translate('Delivery_man_not_found')]],
            ], 404);
        }

        // Read first: changing the status leaves the app in another language.
        $message = translate('Delivery_man_assigned_successfully');
        $this->deliveryManAssignmentService->assignDeliveryMan(
            orderId: $request['order_id'],
            deliveryManId: $request['delivery_man_id'],
            assignedById: $request['delivery_man']['id'],
            assignedByType: 'delivery_man',
        );

        return response()->json(['status' => 1, 'message' => $message]);
    }

    public function getDeliveryMen(): JsonResponse
    {
        return response()->json($this->deliveryAppStaffService->getDeliveryMen());
    }

    public function getDashboardStats(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $dateFrom = Carbon::parse($request['date_from'] ?? $request['date_to'] ?? 'today');
        $dateTo = Carbon::parse($request['date_to'] ?? $request['date_from'] ?? 'today');

        return response()->json($this->deliveryAppStaffService->getStats(dateFrom: $dateFrom, dateTo: $dateTo));
    }

    /**
     * @param  array{status: bool, message: string}  $result
     */
    /**
     * Items of a delivered order for other products: a new order asks the customer for the difference only.
     */
    public function exchangeOrder(StaffOrderExchangeRequest $request, OrderExchangeService $orderExchangeService): JsonResponse
    {
        $result = $orderExchangeService->createExchange(
            orderId: (int) $request['order_id'],
            data: $request->getExchangeData(),
            staff: $request['delivery_man'],
        );

        return $this->orderEditResponse(result: $result);
    }

    private function orderEditResponse(array $result): JsonResponse
    {
        if (! $result['status']) {
            return response()->json(['errors' => [['code' => 'order', 'message' => $result['message']]]], 403);
        }

        return response()->json([...$result, 'status' => 1]);
    }

    private function orderNotFoundResponse(): JsonResponse
    {
        return response()->json([
            'errors' => [['code' => 'order_id', 'message' => translate('Order_not_found')]],
        ], 404);
    }
}
