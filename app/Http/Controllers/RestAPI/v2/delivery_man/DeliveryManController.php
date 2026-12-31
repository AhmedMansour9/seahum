<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Enums\DeliveryManAppRole;
use App\Enums\OrderSource;
use App\Events\OrderStatusEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\v2\DeliveryMan\DeliveryManOrderDeliveryVerificationRequest;
use App\Http\Requests\API\v2\DeliveryMan\DeliveryManUpdateInfoRequest;
use App\Models\BusinessSetting;
use App\Models\DeliveryHistory;
use App\Models\DeliveryMan;
use App\Models\DeliveryManDevice;
use App\Models\DeliverymanNotification;
use App\Models\DeliveryManTransaction;
use App\Models\DeliverymanWallet;
use App\Models\EmergencyContact;
use App\Models\Order;
use App\Models\OrderDeliveryVerification;
use App\Models\OrderDetail;
use App\Models\OrderEditHistory;
use App\Models\Review;
use App\Models\User;
use App\Services\DeliveryAppStaffService;
use App\Services\DeliveryManLocationService;
use App\Services\DeliveryManOrderActionService;
use App\Services\DeliveryManOrderDisplayService;
use App\Services\EasyOrdersWebhookService;
use App\Services\OrderContactService;
use App\Services\OrderPaymentProofService;
use App\Services\OrderStatusUpdateService;
use App\Services\WhatsAppConfirmationLogService;
use App\Traits\CommonTrait;
use App\Utils\BusinessDay;
use App\Utils\CustomerManager;
use App\Utils\Helpers;
use App\Utils\ImageManager;
use App\Utils\OrderManager;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class DeliveryManController extends Controller
{
    use CommonTrait;

    public function __construct(
        private Order $order,
        private DeliveryManOrderDisplayService $deliveryManOrderDisplayService,
        private OrderPaymentProofService $orderPaymentProofService,
        private OrderStatusUpdateService $orderStatusUpdateService,
        private EasyOrdersWebhookService $easyOrdersWebhookService,
        private WhatsAppConfirmationLogService $whatsAppConfirmationLogService,
        private OrderContactService $orderContactService,
        private DeliveryManLocationService $deliveryManLocationService,
        private DeliveryAppStaffService $deliveryAppStaffService,
        private DeliveryManOrderActionService $deliveryManOrderActionService,
    ) {}

    public function info(Request $request): JsonResponse
    {
        $d_man = $request['delivery_man'];
        $delivery_man = DeliveryMan::where(['id' => $d_man['id']])->with(['review'])->first();
        $wallet = DeliverymanWallet::where('delivery_man_id', $request['delivery_man']['id'])->first();
        $withdrawable_balance = CommonTrait::delivery_man_withdrawable_balance($request['delivery_man']['id']);
        $total_earn = CommonTrait::delivery_man_total_earn($request['delivery_man']['id']);
        $order = Order::where('delivery_man_id', $request['delivery_man']['id'])->get();
        $completed_delivery = $order->where('order_status', 'delivered')->count();
        $pause_delivery = $order->where('is_pause', 1)->count();
        $pending_delivery = $order->where('order_status', 'pending')->count();
        $total_deposit = DeliveryManTransaction::where(['delivery_man_id' => $request['delivery_man']['id'], 'transaction_type' => 'cash_in_hand'])->sum('credit');

        $request['delivery_man']['withdrawable_balance'] = $withdrawable_balance;
        $request['delivery_man']['current_balance'] = $wallet->current_balance ?? 0;
        $request['delivery_man']['cash_in_hand'] = $wallet->cash_in_hand ?? 0;
        $request['delivery_man']['pending_withdraw'] = $wallet->pending_withdraw ?? 0;
        $request['delivery_man']['total_withdraw'] = $wallet->total_withdraw ?? 0;
        $request['delivery_man']['total_earn'] = $total_earn;
        $request['delivery_man']['completed_delivery'] = $completed_delivery;
        $request['delivery_man']['pending_delivery'] = $pending_delivery;
        $request['delivery_man']['total_delivery'] = $order->count();
        $request['delivery_man']['pause_delivery'] = $pause_delivery;
        $request['delivery_man']['total_deposit'] = $total_deposit;
        $request['delivery_man']['average_rating'] = count($delivery_man->rating) > 0 ? number_format($delivery_man->rating[0]->average, 2, '.', ' ') : 0;
        $today = now(config('order_regions.timezone'))->startOfDay();
        $request['delivery_man']['day_summaries'] = [
            'today' => $this->deliveryAppStaffService->getDeliveryManDaySummary(deliveryManId: (int) $d_man['id'], day: $today),
            'yesterday' => $this->deliveryAppStaffService->getDeliveryManDaySummary(deliveryManId: (int) $d_man['id'], day: $today->copy()->subDay()),
            'day_before_yesterday' => $this->deliveryAppStaffService->getDeliveryManDaySummary(deliveryManId: (int) $d_man['id'], day: $today->copy()->subDays(2)),
        ];

        return response()->json($request['delivery_man'], 200);
    }

    public function get_current_orders(Request $request)
    {
        $deliveryMan = $request['delivery_man'];
        $orders = Order::with(['shippingAddress', 'customer', 'seller.shop'])
            ->whereIn('order_status', ['pending', 'processing', 'out_for_delivery', 'confirmed'])
            ->where(['delivery_man_id' => $deliveryMan['id']])
            ->manuallyRanked()
            ->orderByRaw('expected_delivery_date is null')
            ->orderBy('expected_delivery_date', 'asc')
            ->latest()
            ->get();

        return response()->json($this->deliveryManOrderDisplayService->prepareOrders(orders: $orders), 200);
    }

    public function record_location_data(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required',
            'longitude' => 'required',
            'latitude' => 'required',
            'location' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $deliveryMan = $request['delivery_man'];
        DB::table('delivery_histories')->insert([
            'order_id' => $request['order_id'],
            'deliveryman_id' => $deliveryMan['id'],
            'longitude' => $request['longitude'],
            'latitude' => $request['latitude'],
            'time' => now(),
            'location' => $request['location'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'location recorded'], 200);
    }

    /**
     * Store a batch of all-day tracking points the delivery man's app collected while online.
     * Separate from per-order tracking: no order is involved, the delivery man comes from the auth token,
     * and each point carries its own capture time so a batch keeps the real spacing between points.
     */
    public function record_day_location(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'points' => 'required|array|min:1|max:120',
            'points.*.latitude' => 'required|numeric|between:-90,90',
            'points.*.longitude' => 'required|numeric|between:-180,180',
            'points.*.accuracy' => 'nullable|numeric|min:0',
            'points.*.recorded_at' => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $now = now();
        $points = [];
        foreach ($request['points'] as $point) {
            $points[] = [
                'latitude' => (float) $point['latitude'],
                'longitude' => (float) $point['longitude'],
                'accuracy' => isset($point['accuracy']) ? (float) $point['accuracy'] : null,
                'recorded_at' => $this->parseRecordedAt($point['recorded_at'] ?? null, $now),
            ];
        }

        $stored = $this->deliveryManLocationService->recordPoints((int) $request['delivery_man']['id'], $points);

        return response()->json(['message' => 'locations recorded', 'stored' => $stored], 200);
    }

    /**
     * Turn a client-supplied epoch-millisecond timestamp into a Carbon time, falling back to now and
     * never trusting a time in the future (a wrong device clock otherwise poisons the day's track).
     */
    private function parseRecordedAt(mixed $value, Carbon $now): Carbon
    {
        if ($value === null || ! is_numeric($value)) {
            return $now->copy();
        }

        $recordedAt = Carbon::createFromTimestampMs((int) $value, config('app.timezone'));

        return $recordedAt->greaterThan($now) ? $now->copy() : $recordedAt;
    }

    public function get_order_history(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }
        $deliveryMan = $request['delivery_man'];
        $history = DeliveryHistory::where(['order_id' => $request['order_id'], 'deliveryman_id' => $deliveryMan['id']])->get();

        return response()->json($history, 200);
    }

    public function update_order_status(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required',
            'status' => 'required|in:delivered,canceled,returned,out_for_delivery',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $deliveryMan = $request['delivery_man'];
        if ($request['status'] == 'canceled' && !$this->deliveryManOrderActionService->isAllowed(action: 'cancel', account: $deliveryMan)) {
            return $this->respondOnlyTheOfficeMay();
        }
        $cause = null;
        if ($request['status'] == 'canceled') {
            $cause = $request['cause'];
        }

        $order = Order::with(['customer', 'deliveryMan', 'latestEditHistory'])->where(['delivery_man_id' => $deliveryMan['id'], 'id' => $request['order_id']])->first();

        if ($order->order_status == 'delivered') {
            return response()->json(['success' => 0, 'message' => 'order is already delivered.'], 200);
        }

        Order::where(['id' => $request['order_id'], 'delivery_man_id' => $deliveryMan['id']])->update([
            'order_status' => $request['status'],
            'cause' => $cause,
        ]);

        if (isset($deliveryMan['id']) && $request['status'] == 'delivered') {
            // Delivering does not settle the payment: it stays as it was until admin confirms it.
            Order::where(['id' => $request['order_id']])->update([
                'order_amount' => $order['order_amount'] + $order['edit_due_amount'],
                'edit_due_amount' => 0,
            ]);

            $order = Order::with(['customer', 'deliveryMan', 'latestEditHistory'])
                ->where(['delivery_man_id' => $deliveryMan['id'], 'id' => $request['order_id']])->first();
            $deliveryManWallet = DeliverymanWallet::where('delivery_man_id', $deliveryMan['id'])->first();

            $cashInHand = 0;
            if ($order->payment_method == 'cash_on_delivery') {
                $cashInHand = $order->order_amount;
            } else {
                if (
                    $order?->latestEditHistory &&
                    $order?->latestEditHistory?->order_due_payment_status == 'paid' &&
                    $order?->latestEditHistory?->order_due_payment_method == 'cash_on_delivery'
                ) {
                    $cashInHand += $order?->latestEditHistory?->order_due_amount ?? 0;
                }
            }

            if (empty($deliveryManWallet)) {
                DeliverymanWallet::create([
                    'delivery_man_id' => $deliveryMan['id'],
                    'current_balance' => $order?->deliveryman_charge ?? 0,
                    'cash_in_hand' => $cashInHand,
                    'pending_withdraw' => 0,
                    'total_withdraw' => 0,
                ]);
            } else {
                $deliveryManWallet->cash_in_hand += $cashInHand;
                $deliveryManWallet->current_balance += $order->deliveryman_charge ?? 0;
                $deliveryManWallet->save();
            }
        }
        if ($request['status'] == 'out_for_delivery') {
            event(new OrderStatusEvent(key: 'out_for_delivery', type: 'customer', order: $order));
        } elseif ($request['status'] == 'delivered') {
            event(new OrderStatusEvent(key: 'delivered', type: 'customer', order: $order));
        } elseif ($request['status'] == 'canceled') {
            event(new OrderStatusEvent(key: 'canceled', type: 'delivery_man', order: $order));
        }

        OrderManager::getStockUpdateOnOrderStatusChange($order, $request['status']);
        OrderManager::generateReferBonusForFirstOrder(orderId: $order['id']);

        if ($request['status'] == 'delivered' && $order['seller_id'] != null) {
            OrderManager::getWalletManageOnOrderStatusChange($order, 'delivery man');
            OrderDetail::where('order_id', $order->id)->update(
                ['delivery_status' => 'delivered']
            );
        }

        $refEarningStatus = BusinessSetting::where('type', 'ref_earning_status')->first()->value ?? 0;
        $refEarningExchangeRate = BusinessSetting::where('type', 'ref_earning_exchange_rate')->first()->value ?? 0;

        $walletStatus = getWebConfig(name: 'wallet_status');
        if (! $order->is_guest && $walletStatus == 1 && $refEarningStatus == 1 && $request['status'] == 'delivered' && $order->payment_status == 'paid') {

            $customer = User::find($order->customer_id);
            $isFirstOrder = Order::where(['customer_id' => $order->customer_id, 'order_status' => 'delivered', 'payment_status' => 'paid'])->count();
            $referredByUser = User::find($customer->referred_by);

            if ($isFirstOrder == 1 && isset($customer->referred_by) && isset($referredByUser)) {
                CustomerManager::create_wallet_transaction($referredByUser->id, floatval($refEarningExchangeRate), 'add_fund_by_admin', 'earned_by_referral');
            }
        }
        self::add_order_status_history($order->id, $deliveryMan['id'], $request['status'], 'delivery_man', $request['cause']);

        return response()->json(['message' => 'Order status updated successfully!'], 200);
    }

    public function update_expected_delivery(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required',
            'expected_delivery_date' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $d_man = $request['delivery_man'];
        if (!$this->deliveryManOrderActionService->isAllowed(action: 'postpone', account: $d_man)) {
            return $this->respondOnlyTheOfficeMay();
        }
        $order = Order::with(['deliveryMan'])->where(['delivery_man_id' => $d_man['id'], 'id' => $request['order_id']])->first();

        if ($order->order_status == 'delivered') {
            return response()->json(['success' => 0, 'message' => 'order is already delivered.'], 200);
        }

        $order->expected_delivery_date = $request['expected_delivery_date'];
        $order->cause = $request['cause'];
        $order->save();
        CommonTrait::add_expected_delivery_date_history($order->id, $d_man['id'], $request['expected_delivery_date'], 'delivery_man', $request['cause']);

        OrderStatusEvent::dispatch('order_rescheduled_message', 'delivery_man', $order);

        return response()->json(['message' => 'Order status updated successfully!'], 200);
    }

    private function respondOnlyTheOfficeMay(): JsonResponse
    {
        return response()->json(['errors' => [['code' => 'action', 'message' => translate('only_the_office_postpones_and_cancels_orders')]]], 403);
    }

    public function order_update_is_pause(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required',
            'is_pause' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $deliveryMan = $request['delivery_man'];
        $order = Order::where(['delivery_man_id' => $deliveryMan['id'], 'id' => $request['order_id']])->first();

        if ($order->order_status == 'delivered') {
            return response()->json(['success' => 0, 'message' => 'order is already delivered.'], 200);
        }

        $order->is_pause = $request['is_pause'];
        $order->cause = $request['cause'];
        $order->save();

        return response()->json(['message' => 'Order status updated successfully!'], 200);
    }

    public function get_order_details(Request $request): JsonResponse
    {
        $deliveryMan = $request['delivery_man'];
        $order = Order::with(['details' => function ($query) {
            return $query->with(['order' => function ($query) {
                return $query->with(['shippingAddress', 'customer', 'seller.shop']);
            }, 'latestEditHistory']);
        }, 'shippingAddress', 'customer', 'seller.shop', 'latestEditHistory'])
            ->where(['delivery_man_id' => $deliveryMan['id'], 'id' => $request['order_id']])->first();

        $details = $order?->details?->map(function ($detail) use ($order) {
            $data = $detail->toArray();
            $data['is_pause'] = $order['is_pause'];
            $data['variation'] = is_array($data['variation']) ? $data['variation'] : json_decode($data['variation'], true);

            $product = is_array($data['product_details']) ? $data['product_details'] : json_decode($data['product_details'], true);
            $product['thumbnail_full_url'] = $detail?->productAllStatus?->thumbnail_full_url;
            $product['id'] = is_numeric($product['id'] ?? null) ? (int) $product['id'] : null;
            $data['product_details'] = Helpers::product_data_formatting_for_json_data($product);

            return $data;
        });

        return response()->json($details, 200);
    }

    public function get_all_orders(Request $request): JsonResponse
    {
        $deliveryMan = $request['delivery_man'];

        $query = Order::with(['shippingAddress', 'customer', 'seller.shop'])
            ->where(['delivery_man_id' => $deliveryMan->id])
            ->when(! empty($request->search), function ($query) use ($request) {
                return $query->where(function ($query) use ($request) {
                    return $query->where('id', 'like', "%{$request['search']}%")
                        ->orWhere('shipping_address_data', 'like', "%{$request['search']}%")
                        ->orWhereHas('customer', function ($query) use ($request) {
                            return $query->where('phone', 'like', "%{$request['search']}%");
                        });
                });
            })
            ->when(isset($request['status']) && ! empty($request['status']), function ($query) use ($request) {
                return $query->where('order_status', $request['status']);
            })
            ->when(isset($request['is_pause']) && in_array($request['is_pause'], [0, 1]), function ($query) use ($request) {
                return $query->where('is_pause', $request['is_pause']);
            })
            ->when(isset($request['date_type']) && $request['date_type'] == 'today', function ($query) {
                return $query->whereBetween('updated_at', BusinessDay::todayRange());
            })
            ->when(isset($request['date_type']) && $request['date_type'] == 'this_week', function ($query) {
                $query->whereBetween('updated_at', [Carbon::now()->startOfWeek(), Carbon::now()->endOfWeek()]);
            })
            ->when(isset($request['date_type']) && $request['date_type'] == 'this_month', function ($query) {
                $query->whereMonth('updated_at', Carbon::now()->month)
                    ->whereYear('updated_at', Carbon::now()->year);
            })
            ->when(isset($request['date_type']) && $request['date_type'] == 'this_year', function ($query) {
                $query->whereYear('updated_at', Carbon::now()->year);
            })
            ->when(isset($request['date_type']) && $request['date_type'] == 'custom_date' && ! empty($request->start_date) && ! empty($request->end_date), function ($query) use ($request) {
                $start_date = Carbon::parse($request['start_date'])->format('Y-m-d 00:00:00');
                $end_data = Carbon::parse($request['end_date'])->format('Y-m-d 23:59:59');

                return $query->whereBetween('updated_at', [$start_date, $end_data]);
            })
            ->manuallyRanked()
            ->latest();

        // Opt-in pagination: thousands of already-installed old app builds call this endpoint expecting the
        // full list and send no paging params, so they must keep getting every order. Only the new app build
        // sends limit/offset and gets a paged, wrapped response.
        if ($request->filled('limit') || $request->filled('offset')) {
            $limit = max(1, (int) $request->input('limit', 20));
            $page = max(1, (int) $request->input('offset', 1));
            $paginator = $query->paginate(perPage: $limit, page: $page);

            return response()->json([
                'total_size' => $paginator->total(),
                'limit' => $limit,
                'offset' => $page,
                'orders' => $this->deliveryManOrderDisplayService->prepareOrders(orders: $paginator->getCollection())->values(),
            ], 200);
        }

        return response()->json($this->deliveryManOrderDisplayService->prepareOrders(orders: $query->get()), 200);
    }

    public function getOrderItem(Request $request): JsonResponse
    {
        $order = Order::with(['shippingAddress', 'customer', 'seller.shop'])->where(['id' => $request['id']])->first();

        return response()->json($this->deliveryManOrderDisplayService->prepareOrder(order: $order), 200);
    }

    public function get_last_location(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $last_data = DeliveryHistory::where(['order_id' => $request['order_id']])->latest()->first();

        return response()->json($last_data, 200);
    }

    /**
     * The delivery man's own "paid online" button, separate from delivering: marks the order (and any amount
     * added by an order edit) as paid, with a screenshot of the customer's transfer. Delivering never does this.
     */
    public function markOrderPaid(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required',
            'payment_proof' => 'required|image|mimes:jpg,jpeg,png,webp,heic|max:10240',
        ], [
            'payment_proof.required' => translate('please_upload_the_transfer_screenshot'),
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $deliveryMan = $request['delivery_man'];
        $order = Order::with('latestEditHistory')->where(['delivery_man_id' => $deliveryMan['id'], 'id' => $request['order_id']])->first();
        if (empty($order)) {
            return response()->json(['errors' => [['code' => 'order', 'message' => translate('not found!')]]], 404);
        }

        if ($order['payment_status'] === 'paid' && ($order['edit_due_amount'] ?? 0) <= 0) {
            return response()->json(['message' => translate('Order_already_paid')], 200);
        }

        DB::transaction(function () use ($request, $order, $deliveryMan) {
            $this->orderPaymentProofService->store(
                orderId: $order['id'],
                image: $request->file('payment_proof'),
                uploadedByType: 'delivery_man',
                uploadedById: $deliveryMan['id'],
                uploadedByName: trim(($deliveryMan['f_name'] ?? '').' '.($deliveryMan['l_name'] ?? '')),
            );

            Order::where('id', $order['id'])->update([
                'order_amount' => $order['order_amount'] + $order['edit_due_amount'],
                'payment_status' => 'paid',
                'edit_due_amount' => 0,
            ]);

            if ($order->latestEditHistory) {
                OrderEditHistory::where('id', $order->latestEditHistory->id)->update([
                    'order_due_payment_status' => 'paid',
                    'order_due_payment_method' => $order->latestEditHistory->order_due_payment_method ?? 'cash_on_delivery',
                    'order_due_payment_note' => 'Marked as paid by deliveryman',
                ]);
            }
        });

        if ($order['order_status'] === 'delivered') {
            OrderManager::generateReferBonusForFirstOrder(orderId: $order['id']);
        }

        return response()->json(['message' => translate('Payment status updated')], 200);
    }

    /**
     * The assigned delivery man flips a paid order back to unpaid, the same way admin does from the delivery app.
     * Marking paid stays on markOrderPaid, which requires the transfer screenshot.
     */
    public function markOrderUnpaid(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $order = Order::where(['delivery_man_id' => $request['delivery_man']['id'], 'id' => $request['order_id']])->first();
        if (empty($order)) {
            return response()->json(['errors' => [['code' => 'order', 'message' => translate('not found!')]]], 404);
        }

        if ($order['payment_status'] !== 'paid') {
            return response()->json(['message' => translate('Payment status updated')], 200);
        }

        if ($order['order_source'] === OrderSource::EasyOrders) {
            $this->easyOrdersWebhookService->updateAdminOrderPaymentStatus(orderId: $order['id'], paymentStatus: 'unpaid');

            return response()->json(['message' => translate('Payment status updated')], 200);
        }

        $result = $this->orderStatusUpdateService->updatePaymentStatus(orderId: $order['id'], paymentStatus: 'unpaid');
        if ($result['status'] === 0) {
            return response()->json(['errors' => [['code' => 'order', 'message' => $result['message']]]], 403);
        }

        return response()->json(['message' => translate('Payment status updated')], 200);
    }

    /**
     * The app reports that its user opened WhatsApp with the order confirmation message; it is posted to the staff Telegram group.
     * Delivery men can report only their own orders, staff any order.
     */
    public function whatsAppConfirmationSent(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $sender = $request['delivery_man'];
        $isStaff = ($sender['app_role'] ?? DeliveryManAppRole::DeliveryMan)->isStaff();
        $order = Order::where(['id' => $request['order_id'], 'order_type' => 'default_type'])
            ->when(! $isStaff, fn ($query) => $query->where('delivery_man_id', $sender['id']))
            ->first();
        if (empty($order)) {
            return response()->json(['errors' => [['code' => 'order', 'message' => translate('not found!')]]], 404);
        }

        $this->orderContactService->record(orderId: $order['id'], result: 'whatsapp_sent');
        $message = $this->whatsAppConfirmationLogService->buildMessage(order: $order, sender: $sender, sentAt: now());
        dispatch(fn () => app(WhatsAppConfirmationLogService::class)->send(message: $message))->afterResponse();

        return response()->json(['message' => 'ok'], 200);
    }

    public function order_payment_status_update(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required',
            'payment_status' => 'required|in:paid',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $deliveryMan = $request['delivery_man'];
        $order = Order::where(['delivery_man_id' => $deliveryMan['id'], 'id' => $request['order_id']])->first();
        if (! empty($order)) {
            /*
             * Delivery men no longer mark orders as paid; admin confirms payments. The app sends this call
             * right before marking the order delivered, so it still answers success to keep that flow going.
             */
            return response()->json(['message' => translate('payment_status_is_confirmed_by_admin')], 200);
        }

        return response()->json([
            'errors' => [
                ['code' => 'order', 'message' => translate('not found!')],
            ],
        ], 404);
    }

    public function update_fcm_token(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'fcm_token' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $deliveryMan = $request['delivery_man'];
        $device = $request['delivery_man_device'];
        $device->update(['fcm_token' => $request['fcm_token']]);

        /** Same push token means the same app install logged in again, so its older sessions are dead. */
        DeliveryManDevice::where(['fcm_token' => $request['fcm_token']])->where('id', '!=', $device['id'])->delete();

        DeliveryMan::where(['id' => $deliveryMan['id']])->update([
            'fcm_token' => $request['fcm_token'],
        ]);

        return response()->json(['message' => 'successfully updated!'], 200);
    }

    public function delivery_wise_earned(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'offset' => 'required',
            'limit' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }
        $dateType = $request['type'] ?? 'all';
        $delivery_man = $request->delivery_man;

        $order = Order::with(['seller.shop', 'customer'])->where(['delivery_man_id' => $delivery_man->id, 'payment_status' => 'paid']);

        if (isset($request->start_date) && isset($request->end_date)) {
            $start_date = Carbon::parse($request['start_date'])->format('Y-m-d 00:00:00');
            $end_data = Carbon::parse($request['end_date'])->format('Y-m-d 23:59:59');

            $order->whereBetween('updated_at', [$start_date, $end_data]);
        } elseif ($dateType == 'TodayEarn') {
            $start_time = Carbon::now()->startOfDay()->format('Y-m-d H:i:s');
            $end_time = Carbon::now()->endOfDay()->format('Y-m-d H:i:s');

            $order->whereBetween('created_at', [$start_time, $end_time]);
        } elseif ($dateType == 'ThisWeekEarn') {
            $start_date = Carbon::now()->startOfWeek()->format('Y-m-d H:i:s');
            $end_data = Carbon::now()->endOfWeek()->format('Y-m-d H:i:s');

            $order->whereBetween('created_at', [$start_date, $end_data]);
        } elseif ($dateType == 'ThisMonthEarn') {
            $start_date = date('Y-m-01 00:00:00');
            $end_data = date('Y-m-t 23:59:59');

            $order->whereBetween('created_at', [$start_date, $end_data]);
        }

        $orders = $order->latest()->paginate($request['limit'], ['*'], 'page', $request['offset']);

        $data['total_size'] = $orders->total();
        $data['limit'] = $request['limit'];
        $data['offset'] = $request['offset'];
        $data['orders'] = $orders->items();

        return response()->json($data, 200);

    }

    public function search(Request $request): JsonResponse
    {

        $delivery_man = $request['delivery_man'];
        $order = Order::where('id', 'like', '%'.$request->input('search').'%')
            ->where('delivery_man_id', $delivery_man->id)->get();

        if (empty(json_decode($order))) {
            $terms = explode(' ', $request->input('search'));

            $users = User::where(function ($query) use ($terms) {
                foreach ($terms as $term) {
                    $query->orWhere('f_name', 'like', '%'.$term.'%')
                        ->orWhere('l_name', 'like', '%'.$term.'%');
                }
            })->pluck('id');

            $order = Order::whereIn('customer_id', $users)->where('delivery_man_id', $delivery_man->id)->get();

            if (! empty(json_decode($order))) {
                return response()->json($order, 200);
            }

            return response()->json('No Result Found', 400);
        }

        return response()->json($order, 200);

    }

    public function profile_dashboard_counts(Request $request): JsonResponse
    {
        $delivery_man = $request['delivery_man'];
        $orders = Order::where('delivery_man_id', $delivery_man->id);
        $data = DeliverymanWallet::where('delivery_man_id', $delivery_man->id)->first();

        $data['total_delivery_count'] = $orders->count();
        $data['delivered_orders'] = $orders->where('order_status', 'delivered')->count();

        return response()->json($data);
    }

    public function change_status(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }
        $delivery_man = $request['delivery_man'];
        $delivery_man = DeliveryMan::find($delivery_man->id);
        $delivery_man->is_active = $request->status;

        if ($delivery_man->save()) {
            return response()->json('Status changed successfully', 200);
        } else {
            return response()->json('Status change failed!', 403);
        }
    }

    public function update_info(DeliveryManUpdateInfoRequest $request): JsonResponse
    {
        $delivery_man = DeliveryMan::find($request['delivery_man']->id);
        $image = $request->file('image');
        if ($image != null) {
            $imageName = ImageManager::update('delivery-man/', $delivery_man->image, 'webp', $request->file('image'));
        } else {
            $imageName = $delivery_man->image;
        }

        $delivery_man->f_name = $request['f_name'];
        $delivery_man->l_name = $request['l_name'];
        $delivery_man->address = $request['address'];
        $delivery_man->image = $imageName;
        if (! empty($request->password)) {
            $delivery_man->password = bcrypt(str_replace(' ', '', $request['password']));
        }

        if ($delivery_man->save()) {
            return response()->json(['message' => translate('Profile updated successfully')], 200);
        } else {
            return response()->json(['message' => translate('Profile update failed!'), 403]);
        }
    }

    public function bank_info(Request $request): JsonResponse
    {
        $delivery_man = $request['delivery_man'];
        $delivery_man->bank_name = $request->bank_name;
        $delivery_man->branch = $request->branch;
        $delivery_man->account_no = $request->account_no;
        $delivery_man->holder_name = $request->holder_name;

        if ($delivery_man->save()) {
            return response()->json(['message' => translate('Bank Info updated successfully')], 200);
        } else {
            return response()->json(['message' => translate('Bank Info update failed!'), 403]);
        }
    }

    public function collected_cash_history(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'offset' => 'required',
            'limit' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $dateType = $request->type;
        $delivery_man_id = $request['delivery_man']->id;

        $collect_cash_history = DeliveryManTransaction::where(['delivery_man_id' => $delivery_man_id, 'transaction_type' => 'cash_in_hand']);

        if (isset($request->start_date) && isset($request->end_date)) {
            $start_date = Carbon::parse($request['start_date'])->format('Y-m-d 00:00:00');
            $end_data = Carbon::parse($request['end_date'])->format('Y-m-d 23:59:59');

            $collect_cash_history->whereBetween('created_at', [$start_date, $end_data]);
        } elseif ($dateType == 'TodayPaid') {
            $start_time = Carbon::now()->startOfDay()->format('Y-m-d H:i:s');
            $end_time = Carbon::now()->endOfDay()->format('Y-m-d H:i:s');

            $collect_cash_history->whereBetween('created_at', [$start_time, $end_time]);
        } elseif ($dateType == 'ThisWeekPaid') {
            $start_date = Carbon::now()->startOfWeek()->format('Y-m-d H:i:s');
            $end_data = Carbon::now()->endOfWeek()->format('Y-m-d H:i:s');

            $collect_cash_history->whereBetween('created_at', [$start_date, $end_data]);
        } elseif ($dateType == 'ThisMonthPaid') {
            $start_date = date('Y-m-01 00:00:00');
            $end_data = date('Y-m-t 23:59:59');

            $collect_cash_history->whereBetween('created_at', [$start_date, $end_data]);
        }
        $collect_cash_history = $collect_cash_history->latest()->paginate($request['limit'], ['*'], 'page', $request['offset']);

        $data = [];
        $data['total_size'] = $collect_cash_history->total();
        $data['limit'] = $request['limit'];
        $data['offset'] = $request['offset'];
        $data['deposit'] = $collect_cash_history->items();

        return response()->json($data, 200);
    }

    public function emergency_contact_list(Request $request)
    {

        $list = EmergencyContact::where(['user_id' => $request['delivery_man']->seller_id, 'status' => 1])->get();
        $data = [];
        $data['contact_list'] = $list;

        return response()->json($data, 200);
    }

    public function review_list(Request $request): JsonResponse
    {
        $dm = $request['delivery_man'];

        $reviews = Review::with(['customer', 'order', 'reply'])
            ->when($request->is_saved, function ($query) {
                $query->where('is_saved', 1);
            })
            ->where('delivery_man_id', $dm->id)
            ->latest('updated_at')
            ->paginate($request['limit'], ['*'], 'page', $request['offset']);

        $data = [];
        $data['total_size'] = $reviews->total();
        $data['limit'] = $request['limit'];
        $data['offset'] = $request['offset'];
        $data['review'] = $reviews->items();

        return response()->json($data, 200);
    }

    public function is_online(Request $request): JsonResponse
    {
        $dm = $request['delivery_man'];
        $delivery_man = '';
        if ($request->is_online == '0') {
            $delivery_man = DeliveryMan::whereHas('orders', function ($query) {
                $query->where(['order_status' => 'out_for_delivery', 'is_pause' => 0]);
            })->find($request['delivery_man']->id);
        }

        if ($request->is_online == '0' && $delivery_man) {
            return response()->json(['message' => translate("You have ongoing order. You can't go offline now!")], 403);
        } else {
            $dm->is_online = $request->is_online;
            $dm->save();

            return response()->json(['message' => translate('update successfully!')], 200);
        }
    }

    public function get_all_notification(Request $request): JsonResponse
    {
        $notifications = DeliverymanNotification::with('order')
            ->where(['delivery_man_id' => $request['delivery_man']->id])
            ->orderBy('id', 'desc')
            ->paginate($request['limit'], ['*'], 'page', $request['offset']);

        $data = [];
        $data['total_size'] = $notifications->total();
        $data['limit'] = $request['limit'];
        $data['offset'] = $request['offset'];
        $data['notifications'] = $notifications->items();

        return response()->json($data, 200);
    }

    public function distance_api(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'origin_lat' => 'required',
            'origin_lng' => 'required',
            'destination_lat' => 'required',
            'destination_lng' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $api_key = getWebConfig(name: 'map_api_key_server');

        $response = Http::get('https://maps.googleapis.com/maps/api/distancematrix/json?origins='.$request['origin_lat'].','.$request['origin_lng'].'&destinations='.$request['destination_lat'].','.$request['destination_lng'].'&key='.$api_key);

        return response()->json($response->json(), 200);
    }

    public function is_saved(Request $request): JsonResponse
    {
        $dm = $request['delivery_man'];
        $get_review = Review::where(['id' => $request->review_id, 'delivery_man_id' => $dm->id])->first();

        if (! $get_review) {
            return response()->json([
                'errors' => [[
                    'code' => 'review',
                    'message' => translate('not_found!')],
                ]], 404);
        }
        $get_review->is_saved = $request->is_saved;

        if ($get_review->save()) {
            return response()->json(['message' => translate('update_successfully!')], 200);

        }

        return response()->json([
            'errors' => [[
                'code' => 'update',
                'message' => translate('failed!')],
            ]], 403);

    }

    /** Dellivery man order verification */
    public function verify_order_delivery_otp(Request $request): JsonResponse
    {
        $order = $this->order->where('id', $request['order_id'])->first();

        if ($order->verification_code == $request['verification_code']) {
            $order->verification_status = 1;
            $order->save();

            return response()->json(['message' => translate('otp_verified_successfully')], 200);
        } else {
            return response()->json(['message' => translate('invalid_otp')], 403);
        }
    }

    /**Order Delivery verification */
    public function order_delivery_verification(DeliveryManOrderDeliveryVerificationRequest $request): JsonResponse
    {
        if ($request->has('image')) {
            foreach ($request->file('image') as $key => $img) {
                $data = [
                    'order_id' => $request->order_id,
                    'image' => ImageManager::upload('delivery-man/verification-image/', 'webp', $img),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                OrderDeliveryVerification::create($data);
            }
        }

        return response()->json(['message' => 'successfully_uploaded'], 200);
    }

    /** Resend OTP Verification */
    public function resend_verification_code(Request $request): JsonResponse
    {
        $order = $this->order::with('customer')->where('id', $request['order_id'])->first();

        $fcm_token = $order->customer->cm_firebase_token ?? null;
        $verification_code = rand(100000, 999999);
        $order->verification_code = $verification_code;
        if ($order->save() && ! $order->is_guest && $fcm_token) {
            $data = [
                'title' => translate('order_verification_code'),
                'description' => translate('order_verification_code').' '.$verification_code,
                'order_id' => $order->id,
                'image' => '',
                'type' => 'order',
            ];
            Helpers::send_push_notif_to_device($fcm_token, $data);

            return response()->json(['message' => 'successfully send verification code'], 200);
        } else {
            return response()->json(['message' => 'verification code send failed'], 403);
        }
    }

    public function language_change(Request $request): JsonResponse
    {
        $delivery_man = $request->delivery_man;
        $delivery_man->app_language = $request->current_language;
        $delivery_man->save();

        return response()->json(['message' => 'Successfully change'], 200);
    }
}
