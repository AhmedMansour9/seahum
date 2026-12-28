<?php

namespace App\Http\Controllers\Admin\Order;

use App\Enums\OrderSource;
use App\Enums\DeliveryManAppRole;
use App\Contracts\Repositories\AdminWalletRepositoryInterface;
use App\Contracts\Repositories\AuthorRepositoryInterface;
use App\Contracts\Repositories\OrderEditHistoryRepositoryInterface;
use App\Contracts\Repositories\ProductRepositoryInterface;
use App\Contracts\Repositories\PublishingHouseRepositoryInterface;
use App\Contracts\Repositories\VendorWalletRepositoryInterface;
use App\Contracts\Repositories\WalletTransactionRepositoryInterface;
use App\Events\AddFundToWalletEvent;
use App\Events\OrderEditReturnPaymentEvent;
use App\Events\RefundEvent;
use App\Http\Requests\Admin\RefundStatusRequest;
use App\Models\Order;
use App\Models\OrderEditHistory;
use App\Services\EasyOrdersOrderEditService;
use App\Services\CustomerWalletService;
use App\Services\OrderEditReturnAmountService;
use App\Services\OrderEditService;
use App\Services\OrderInvoicePdfService;
use App\Services\OrderDeliveryPeriodService;
use App\Services\OrderStatusUpdateService;
use App\Services\DeliveryManAssignmentService;
use App\Services\ProductService;
use App\Services\RefundStatusService;
use App\Services\RefundTransactionService;
use App\Traits\OrderEditManager;
use App\Utils\CustomerManager;
use App\Utils\Helpers;
use Carbon\Carbon;
use App\Enums\WebConfigKey;
use App\Exports\OrderExport;
use App\Traits\PdfGenerator;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Enums\GlobalConstant;
use App\Traits\CustomerTrait;
use App\Services\OrderExchangeService;
use App\Services\OrderService;
use App\Events\OrderStatusEvent;
use App\Traits\FileManagerTrait;
use Illuminate\Http\JsonResponse;
use App\Utils\OrderManager;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\BaseController;
use App\Repositories\DeliveryManRepository;
use App\Services\DeliveryCountryCodeService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\View as PdfView;
use App\Contracts\Repositories\OrderRepositoryInterface;
use App\Http\Requests\UploadDigitalFileAfterSellRequest;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use App\Contracts\Repositories\VendorRepositoryInterface;
use App\Contracts\Repositories\CustomerRepositoryInterface;
use App\Contracts\Repositories\OrderDetailRepositoryInterface;
use App\Contracts\Repositories\BusinessSettingRepositoryInterface;
use App\Contracts\Repositories\DeliveryZipCodeRepositoryInterface;
use App\Contracts\Repositories\ShippingAddressRepositoryInterface;
use App\Contracts\Repositories\DeliveryCountryCodeRepositoryInterface;
use App\Contracts\Repositories\OrderExpectedDeliveryHistoryRepositoryInterface;

class OrderController extends BaseController
{
    use CustomerTrait;
    use PdfGenerator;
    use OrderEditManager;
    use FileManagerTrait {
        delete as deleteFile;
        update as updateFile;
    }

    public function __construct(
        private readonly AuthorRepositoryInterface                       $authorRepo,
        private readonly OrderRepositoryInterface                        $orderRepo,
        private readonly CustomerRepositoryInterface                     $customerRepo,
        private readonly VendorRepositoryInterface                       $vendorRepo,
        private readonly BusinessSettingRepositoryInterface              $businessSettingRepo,
        private readonly DeliveryCountryCodeRepositoryInterface          $deliveryCountryCodeRepo,
        private readonly DeliveryZipCodeRepositoryInterface              $deliveryZipCodeRepo,
        private readonly DeliveryManRepository                           $deliveryManRepo,
        private readonly ShippingAddressRepositoryInterface              $shippingAddressRepo,
        private readonly OrderExpectedDeliveryHistoryRepositoryInterface $orderExpectedDeliveryHistoryRepo,
        private readonly OrderDetailRepositoryInterface                  $orderDetailRepo,
        private readonly ProductRepositoryInterface                      $productRepo,
        private readonly ProductService                                  $productService,
        private readonly OrderEditService                                $orderEditService,
        private readonly PublishingHouseRepositoryInterface              $publishingHouseRepo,
        private readonly AdminWalletRepositoryInterface                  $adminWalletRepo,
        private readonly VendorWalletRepositoryInterface                 $vendorWalletRepo,
        private readonly WalletTransactionRepositoryInterface            $walletTransactionRepo,
        private readonly OrderEditHistoryRepositoryInterface             $orderEditHistoryRepo,
    )
    {
    }

    /**
     * @param Request|null $request
     * @param string $type
     * @return View|Collection|LengthAwarePaginator|callable|RedirectResponse|JsonResponse|null Index function is the starting point of a controller
     * Index function is the starting point of a controller
     */
    public function index(Request|null $request, $type = 'all'): View|Collection|LengthAwarePaginator|null|callable|RedirectResponse|JsonResponse
    {
        $status = $type;
        $searchValue = $request['searchValue'];

        $filter = $request['filter'];
        $from = $request['from'];
        $to = $request['to'];

        $this->orderRepo->updateWhere(params: ['checked' => 0], data: ['checked' => 1]);

        $vendorId = $request['seller_id'] == '0' ? 1 : $request['seller_id'];
        if ($request['seller_id'] == null) {
            $vendorIs = 'all';
        } elseif ($request['seller_id'] == 'all') {
            $vendorIs = $request['seller_id'];
        } elseif ($request['seller_id'] == '0') {
            $vendorIs = 'admin';
        } else {
            $vendorIs = 'seller';
        }

        $dateType = $request['date_type'] ?? ($request->filled('delivery_man_id') ? 'today' : null);
        $paymentPaidStatus = $request['payment_status'] ?? [];
        $orderStatus = $request['order_current_status'] ?? [];

        $filters = [
            'order_status' => $status === 'all' ? $orderStatus : $status,
            'filter' => $request['filter'] ?? 'all',
            'date_type' => $dateType,
            'from' => $request['from'],
            'to' => $request['to'],
            'delivery_man_id' => $request->filled('delivery_man_id') ? $request['delivery_man_id'] : null,
            'customer_id' => $request['customer_id'],
            'seller_id' => $vendorId,
            'seller_is' => $vendorIs,
            'postponed' => $request->boolean('postponed'),
            'governorates' => $request->boolean('governorates'),
            'delivery_period' => $request['delivery_period'],
        ];
        $orderAmountSettlement = $request->input('order_amount_settlement', []);

        if (!empty($orderAmountSettlement)) {
            $filters['has_order_edit_settlement'] = $orderAmountSettlement;
        }

        $filterWhereIn = [];
        $filterWhereIn['payment_status'] = $paymentPaidStatus;
        if ($status === 'all') {
            $filterWhereIn['order_status'] = $orderStatus;
        }

        $orderTypes = $request['order_types'] ?? [];
        if (!empty($orderTypes)) {
            $filterWhereIn['order_type'] = $orderTypes;
        }

        $orderSources = $request['order_sources'] ?? [];
        if (!empty($orderSources)) {
            $filterWhereIn['order_source'] = $orderSources;
        }

        $statusCounts = $this->orderRepo->getStatusCounts(
            filters: $filters,
            whereIn: $filterWhereIn,
        );

        $allOrdersInfo = [
            'pending_order' => $statusCounts['pending'] ?? 0,
            'confirmed_order' => $statusCounts['confirmed'] ?? 0,
            'processing_order' => $statusCounts['processing'] ?? 0,
            'out_for_delivery_order' => $statusCounts['out_for_delivery'] ?? 0,
            'delivered_order' => $statusCounts['delivered'] ?? 0,
            'canceled_order' => $statusCounts['canceled'] ?? 0,
            'returned_order' => $statusCounts['returned'] ?? 0,
            'failed_order' => $statusCounts['failed'] ?? 0,
        ];

        $orders = $this->orderRepo->getListWhereIn(
            orderBy: $filters['governorates'] ? ['governorate' => 'asc', 'created_at' => 'desc'] : ['created_at' => 'desc'],
            searchValue: $searchValue,
            filters: $filters,
            whereIn: $filterWhereIn,
            relations: ['details', 'customer', 'seller.shop', 'orderEditHistory'],
            dataLimit: getWebConfig(name: WebConfigKey::PAGINATION_LIMIT)
        );

        $sellers = $this->vendorRepo->getByStatusExcept(
            status: 'pending',
            relations: ['shop'],
            paginateBy: 999999
        );

        $customer = 'all';
        $customerId = $request['customer_id'];

        if (isset($customerId) && $customerId !== 'all' && !is_null($customerId)) {
            $customer = $this->customerRepo->getFirstWhere(params: ['id' => $customerId]);
        }
        $customers = $this->customerRepo->getCustomerNameList(request: $request, dataLimit: 'all')->toArray();
        array_unshift($customers, ['id' => 'all', 'text' => translate('All_Customer')]);
        $vendorId = $request['seller_id'];

        $deliveryMen = $this->deliveryManRepo->getListWhere(
            orderBy: ['f_name' => 'asc'],
            filters: ['seller_id' => 0, 'is_active' => 1, 'app_role' => DeliveryManAppRole::DeliveryMan->value],
            dataLimit: 'all'
        );

        if (request()->ajax() && !request()->hasHeader('X-PJAX')) {
            return response()->json(['orders' => $orders]);
        }

        return view('admin-views.order.list', compact(
            'orders',
            'searchValue',
            'from',
            'to',
            'status',
            'filter',
            'sellers',
            'customer',
            'vendorId',
            'customerId',
            'dateType',
            'allOrdersInfo',
            'paymentPaidStatus',
            'orderStatus',
            'customers',
            'orderTypes',
            'orderSources',
            'deliveryMen',
        ));
    }

    public function easyOrdersIndex(Request $request, string $status = 'all'): View|Collection|LengthAwarePaginator|null|callable|RedirectResponse|JsonResponse
    {
        $request->merge([
            'order_sources' => [OrderSource::EasyOrders->value],
            'status' => $status,
        ]);

        return $this->index($request, $status);
    }

    public function exportEasyOrdersList(Request $request, string $status): BinaryFileResponse|RedirectResponse
    {
        $request->merge(['order_sources' => [OrderSource::EasyOrders->value]]);

        return $this->exportList($request, $status);
    }

    public function orderReturnAmountToCustomer(Request $request, CustomerWalletService $customerWalletService, OrderEditReturnAmountService $orderEditReturnAmountService): RedirectResponse
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:orders,id',
            'amount' => 'required|numeric|min:1',
            'order_return_payment_method' => 'required|string|in:wallet,manually',
            'order_return_payment_note' => 'required|string|max:255',
        ]);
        try {
            $order = $this->orderRepo->getFirstWhere(params: ['id' => $validated['order_id']], relations: ['latestEditHistory']);
            if ($validated['amount'] !== $order['edit_return_amount']) {
                ToastMagic::error(translate('Return amount must be equal to return amount'));
                return redirect()->back();
            }
            DB::beginTransaction();
            if ($validated['order_return_payment_method'] == "wallet" && $order['is_guest'] != 1) {
                if (getWebConfig(name: 'wallet_status') != 1) {
                    ToastMagic::error(translate('Amount_returned_currently_not_possible_to_wallet'));
                    return redirect()->back();
                }
                CustomerManager::create_wallet_transaction($order['customer_id'], $order['edit_return_amount'], 'return_order_amount_by_admin', 'add_wallet_amount', ['payment_method' => 'wallet']);
            }

            $adminWallet = $this->adminWalletRepo->getFirstWhere(params: ['admin_id' => 1]);
            $this->adminWalletRepo->updateWhere(
                params: ['admin_id' => $order['seller_id']],
                data: ['pending_amount' => $adminWallet['pending_amount'] - $order['edit_return_amount']]
            );

            $data = $orderEditReturnAmountService->getReturnAmountData($validated, $order['edit_return_amount']);
            $data += [
                'edit_by' => 'admin',
                'edited_user_id' => auth('admin')->id(),
                'edited_user_name' => auth('admin')->user()?->name,
            ];

            $this->orderEditHistoryRepo->updateWhere(params: ['id' => $order?->latestEditHistory['id']], data: $data);
            $this->orderRepo->updateWhere(params: ['id' => $validated['order_id']], data: [
                'order_amount' => ($order['order_amount'] - $order['edit_return_amount']),
                'edit_return_amount' => 0
            ]);
            DB::commit();

            if (!$order['is_guest']) {
                $orderEditNotificationEvent[] = [
                    'notification' => true,
                    'notificationData' => (object)[
                        'key' => 'order_edit_return_amount_message',
                        'type' => 'customer',
                        'order' => $order,
                    ],
                ];

                foreach ($orderEditNotificationEvent as $orderEditDuePaymentEvent) {
                    if (!empty($orderEditDuePaymentEvent)) {
                        event(new OrderEditReturnPaymentEvent(notification: $orderEditDuePaymentEvent['notificationData']));
                    }
                }
            }

            ToastMagic::success(translate('Amount_returned_successfully'));
            return redirect()->back();

        } catch (\Throwable $exception) {
            DB::rollBack();
            ToastMagic::error(translate('Failed_to_return_amount_') . $exception->getMessage());
            return redirect()->back();
        }

    }

    public function orderDueAmountSwitchToCOD(Request $request)
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:orders,id',
            'order_due_amount' => 'required',
        ]);
        $order = $this->orderRepo->getFirstWhere(params: ['id' => $validated['order_id']]);
        if ($validated['order_due_amount'] != $order['edit_due_amount']) {
            ToastMagic::error(translate('Due_amount_must_be_equal_to_due_amount'));
            return redirect()->back();
        }
        $history = OrderEditHistory::where('order_id', $validated['order_id'])->latest('id')->first();
        if (!$history) {
            ToastMagic::error(translate('No_edit_history_found'));
            return back();
        }
        $history->update([
            'edit_by' => 'admin',
            'edited_user_id' => auth('admin')->id(),
            'edited_user_name' => auth('admin')->user()->name,
            'order_due_payment_method' => 'cash_on_delivery',
            'order_due_payment_note' => 'Switched to COD by admin',
        ]);
        ToastMagic::success(translate('Switched_to_COD_successfully'));
        return redirect()->back();
    }

    public function orderDueAmountMarkAsPaid(Request $request)
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:orders,id',
        ]);
        $order = $this->orderRepo->getFirstWhere(['id' => $validated['order_id']], relations: ['latestEditHistory']);
        if (!$order) {
            ToastMagic::error(translate('Order_not_found'));
            return back();
        }
        if ($order->payment_status === 'paid' && ($order?->latestEditHistory && $order?->latestEditHistory?->order_due_payment_status == 'paid')) {
            ToastMagic::error(translate('Order_already_paid'));
            return back();
        }
        try {
            DB::transaction(function () use ($order, $validated) {
                $order->update([
                    'order_amount' => $order['order_amount'] + $order['edit_due_amount'],
                    'payment_status' => 'paid',
                    'edit_due_amount' => 0,
                ]);

                if ($order?->latestEditHistory) {
                    $this->orderEditHistoryRepo->updateWhere(params: ['id' => $order?->latestEditHistory?->id], data: [
                        'order_due_payment_status' => 'paid',
                        'order_due_payment_method' => $order?->latestEditHistory?->order_due_payment_method,
                        'order_due_transaction_ref' => '',
                        'order_due_payment_note' => 'Marked as paid by admin',
                    ]);
                }
            });
            ToastMagic::success(translate('Mark_as_paid_successfully'));
        } catch (\Throwable $e) {
            ToastMagic::error($e->getMessage());
        }
        return redirect()->back();
    }

    public function exportList(Request $request, $status): BinaryFileResponse|RedirectResponse
    {
        $vendorId = $request['seller_id'] == '0' ? 1 : $request['seller_id'];
        if ($request['seller_id'] == null) {
            $vendorIs = 'all';
        } elseif ($request['seller_id'] == 'all') {
            $vendorIs = $request['seller_id'];
        } elseif ($request['seller_id'] == '0') {
            $vendorIs = 'admin';
        } else {
            $vendorIs = 'seller';
        }

        $dateType = $request['date_type'] ?? ($request->filled('delivery_man_id') ? 'today' : null);
        $filters = [
            'order_status' => $status,
            'filter' => $request['filter'] ?? 'all',
            'date_type' => $dateType,
            'from' => $request['from'],
            'to' => $request['to'],
            'delivery_man_id' => $request->filled('delivery_man_id') ? $request['delivery_man_id'] : null,
            'customer_id' => $request['customer_id'],
            'seller_id' => $vendorId,
            'seller_is' => $vendorIs,
            'postponed' => $request->boolean('postponed'),
            'governorates' => $request->boolean('governorates'),
            'delivery_period' => $request['delivery_period'],
        ];

        $paymentPaidStatus = $request['payment_status'] ?? [];
        $orderStatus = $request['order_current_status'] ?? [];

        $filterWhereIn['payment_status'] = $paymentPaidStatus;
        if ($status == 'all') {
            $filterWhereIn['order_status'] = $orderStatus;
        }

        $orderTypes = $request['order_types'] ?? [];
        if (!empty($orderTypes)) {
            $filterWhereIn['order_type'] = $orderTypes;
            $filters['order_type'] = $orderTypes;
        }

        $orderSources = $request['order_sources'] ?? [];
        if (!empty($orderSources)) {
            $filterWhereIn['order_source'] = $orderSources;
        }
        $orderAmountSettlement = $request->input('order_amount_settlement', []);

        if (!empty($orderAmountSettlement)) {
            $filters['has_order_edit_settlement'] = $orderAmountSettlement;
        }
        $orders = $this->orderRepo->getListWhereIn(orderBy: ['created_at' => 'desc'], searchValue: $request['searchValue'], filters: $filters, whereIn: $filterWhereIn, relations: ['customer', 'seller.shop'], dataLimit: 'all');

        /** order status count  */
        $status_array = [
            'pending' => 0,
            'confirmed' => 0,
            'processing' => 0,
            'out_for_delivery' => 0,
            'delivered' => 0,
            'returned' => 0,
            'failed' => 0,
            'canceled' => 0,
        ];
        $orders?->map(function ($order) use (&$status_array) { // Pass by reference using &
            if (isset($status_array[$order->order_status])) {
                $status_array[$order->order_status]++;
            }
            $order?->orderDetails?->map(function ($details) use ($order) {
                $order['total_qty'] += $details->qty;
                $order['total_price'] += $details->qty * $details->price + ($details->tax_model == 'include' ? $details->qty * $details->tax : 0);
                $order['total_discount'] += $details->discount;
                $order['total_tax'] += $details->tax_model == 'exclude' ? $details->tax : 0;
            });

        });
        /** order status count  */

        /** date */
        $date_type = $request->date_type ?? '';
        $from = match ($date_type) {
            'this_year' => date('Y-01-01'),
            'this_month' => date('Y-m-01'),
            'this_week' => Carbon::now()->subDays(7)->startOfWeek()->format('Y-m-d'),
            default => $request['from'] ?? '',
        };
        $to = match ($date_type) {
            'this_year' => date('Y-12-31'),
            'this_month' => date('Y-m-t'),
            'this_week' => Carbon::now()->startOfWeek()->format('Y-m-d'),
            default => $request['to'] ?? '',
        };
        /** end  */
        $seller = [];
        if ($request['seller_id'] != 'all' && $request->has('seller_id') && $request->seller_id != 0) {
            $seller = $this->vendorRepo->getFirstWhere(['id' => $request['seller_id']]);
        }
        $customer = [];
        if ($request['customer_id'] != 'all' && $request->has('customer_id')) {
            $customer = $this->customerRepo->getFirstWhere(['id' => $request['customer_id']]);
        }

        $data = [
            'data-from' => 'admin',
            'orders' => $orders,
            'order_status' => $status,
            'seller' => $seller,
            'customer' => $customer,
            'status_array' => $status_array,
            'searchValue' => $request['searchValue'],
            'order_type' => $request['filter'] ?? 'all',
            'from' => $from,
            'to' => $to,
            'date_type' => $date_type,
            'defaultCurrencyCode' => getCurrencyCode(),
        ];
        return Excel::download(new OrderExport($data), 'Orders.xlsx');
    }

    public function getView(string|int $id, DeliveryCountryCodeService $service, OrderService $orderService, OrderExchangeService $orderExchangeService): View|RedirectResponse
    {
        $countryRestrictStatus = getWebConfig(name: 'delivery_country_restriction');
        $zipRestrictStatus = getWebConfig(name: 'delivery_zip_code_area_restriction');
        $deliveryCountry = $this->deliveryCountryCodeRepo->getList(dataLimit: 'all');
        $countries = $countryRestrictStatus ? $service->getDeliveryCountryArray(deliveryCountryCodes: $deliveryCountry) : GlobalConstant::COUNTRIES;
        $zipCodes = $zipRestrictStatus ? $this->deliveryZipCodeRepo->getList(dataLimit: 'all') : 0;
        $companyName = getWebConfig(name: 'company_name');
        $companyWebLogo = getWebConfig(name: 'company_web_logo');

        $order = $this->orderRepo->getFirstWhere(
            params: ['id' => $id],
            relations: [
                'details' => function ($query) {
                    $query->with(['product', 'productAllStatus', 'storage']);
                },
                'latestEditHistory',
                'verificationImages',
                'shipping',
                'seller.shop',
                'offlinePayments',
                'deliveryMan',
                'orderEditHistory' => fn($q) => $q->orderBy('id', 'desc'),
                'orderStatusHistory' => function ($query) {
                    $query->orderBy('created_at', 'desc');
                }
            ]
        );

        if (!$order) {
            ToastMagic::error(translate('Order_not_found'));
            return redirect()->route('admin.orders.list', ['status' => 'all']);
        }

        if ($order['init_order_amount'] <= 0) {
            $this->orderRepo->updateWhere(
                params: ['id' => $id],
                data: ['init_order_amount' => $order['order_amount']]
            );
        }

        $physicalProduct = false;
        foreach ($order->details ?? [] as $orderDetail) {
            $orderDetailProduct = json_decode($orderDetail?->product_details, true);
            if (
                (isset($orderDetail?->product?->product_type) && $orderDetail->product->product_type === 'physical') ||
                (isset($orderDetailProduct['product_type']) && $orderDetailProduct['product_type'] === 'physical')
            ) {
                $physicalProduct = true;
                break;
            }
        }
        $whereNotIn = ['order_group_id' => ['def-order-group'], 'id' => [$order['id']]];
        $linkedOrders = $this->orderRepo->getListWhereNotIn(
            filters: ['order_group_id' => $order['order_group_id']],
            whereNotIn: $whereNotIn,
            dataLimit: 'all'
        );

        $totalDelivered = $this->orderRepo->getListWhereCount(filters: [
            'seller_id' => $order['seller_id'],
            'order_status' => 'delivered',
            'order_type' => 'default_type',
        ]);
        $sellerId = $orderService->getDeliveryManOwnerId(order: $order);

        $deliveryMen = $this->deliveryManRepo->getListWhere(filters: ['is_active' => 1, 'seller_id' => $sellerId, 'app_role' => DeliveryManAppRole::DeliveryMan->value], dataLimit: 'all');
        $isOrderOnlyDigital = $orderService->getCheckIsOrderOnlyDigital(order: $order);
        $previousOrder = $this->orderRepo->getPreviousFirstOrderWhere(id: $id);
        $nextOrder = $this->orderRepo->getNextFirstOrderWhere(id: $id);
        $relations = [
            'brand',
            'category',
            'seller.shop',
        ];
        $allProductsList = $this->productRepo->getListWhere(
            filters: ['added_by' => 'in_house'],
            relations: $relations,
            dataLimit: 10
        );
        Session::forget($this->orderEditService->getOrderEditSessionKey(orderId: $order['id']));

        if ($order['order_source'] === OrderSource::EasyOrders) {
            $isOrderEditable = [
                'status' => false,
                'message' => translate('EasyOrders_orders_cannot_be_edited'),
            ];
            $orderProductsSession = ['product_list' => []];
            $editOrderSummary = [];
        } else {
            $isOrderEditable = $this->orderEditService->checkIsOrderEditable(order: $order, type: 'admin', lockedStatuses: EasyOrdersOrderEditService::LOCKED_STATUSES, isOfflinePaymentConfirmationRequired: false);
            $orderProductsSession = $this->orderEditService->getOrderEditSession(order: $order);
            $editOrderSummary = $this->generateEditOrderSummary(order: $order, editedOrder: ($orderProductsSession['product_list'] ?? []), data: [
                'edit_by' => 'admin',
                'edited_user_id' => auth()->guard('admin')->id(),
                'edited_user_name' => auth()->guard('admin')->user()->name,
            ]);
        }

        $orderEditPaymentHistory = $this->orderEditHistoryRepo->getListWhere(
            filters: ['order_id' => $order['id']],
            dataLimit: 'all'
        );
        $orderCount = $order['order_type'] === 'default_type'
            ? $this->orderRepo->getListWhereCount(filters: ['customer_id' => $order['customer_id']])
            : $this->orderRepo->getListWhereCount(filters: ['customer_id' => $order['customer_id'], 'order_type' => 'POS']);

        $orderExchanges = $orderExchangeService->getOrderExchanges(orderId: (int)$order['id']);
        $exchangeableLines = $orderExchangeService->isExchangeable(order: $order) ? $orderExchangeService->getExchangeableLines(order: $order) : collect();
        $exchangeProductOptions = $exchangeableLines->isNotEmpty() ? $orderExchangeService->getProductOptions() : collect();

        $view = $order['order_type'] === 'default_type' ? 'admin-views.order.order-details' : 'admin-views.pos.order.order-details';

        return view($view, compact(
            'order', 'linkedOrders', 'deliveryMen', 'totalDelivered',
            'companyName', 'companyWebLogo', 'physicalProduct',
            'countryRestrictStatus', 'zipRestrictStatus', 'countries', 'zipCodes',
            'orderCount', 'isOrderOnlyDigital', 'previousOrder', 'nextOrder',
            'allProductsList', 'isOrderEditable', 'orderProductsSession',
            'editOrderSummary', 'orderEditPaymentHistory',
            'orderExchanges', 'exchangeableLines', 'exchangeProductOptions'
        ));
    }

    public function generateInvoice(string|int $id, OrderInvoicePdfService $orderInvoicePdfService)
    {
        $order = $this->orderRepo->getFirstWhere(params: ['id' => $id], relations: ['seller', 'shipping', 'details.invoiceProductNameTranslation']);
        $this->ensureCompanyWebLogoPng();
        $mpdfView = PdfView::make('admin-views.order.invoice', $orderInvoicePdfService->getInvoiceViewData(order: $order));
        $this->generatePdf(view: $mpdfView, filePrefix: 'order_invoice_', filePostfix: $order['id'], pdfType: 'invoice');
    }

    /**
     * Download one combined PDF holding the invoice of every selected order.
     */
    public function generateInvoices(Request $request, OrderInvoicePdfService $orderInvoicePdfService): \Illuminate\Http\Response
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $orders = $this->orderRepo->getListWhereIn(
            orderBy: ['id' => 'asc'],
            whereIn: ['id' => $validated['ids']],
            relations: ['seller', 'shipping', 'details.invoiceProductNameTranslation'],
            dataLimit: 'all'
        );
        abort_if($orders->isEmpty(), 404);

        $this->ensureCompanyWebLogoPng();

        return response(
            $orderInvoicePdfService->renderInvoicesPdf(orders: $orders),
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="order_invoices.pdf"',
            ]
        );
    }

    private function ensureCompanyWebLogoPng(): void
    {
        if (is_null(getWebConfig(name: 'company_web_logo_png'))) {
            $logo = $this->businessSettingRepo->getFirstWhere(params: ['type' => 'company_web_logo'])?->value ?? '';
            $this->businessSettingRepo->updateOrInsert(type: 'company_web_logo_png', value: is_array($logo) ? json_encode($logo) : $logo);
        }
    }

    public function printReceipt(string|int $id): View
    {
        $order = $this->orderRepo->getFirstWhere(params: ['id' => $id], relations: ['deliveryMan', 'customer', 'details.invoiceProductNameTranslation', 'luckyWheelGifts']);
        abort_if(is_null($order), 404);

        return $this->getReceiptsView(orders: new Collection([$order]));
    }

    /**
     * The selected orders as the same thermal receipts printed for one order, one receipt per page.
     */
    public function printReceipts(Request $request): View
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $orders = $this->orderRepo->getListWhereIn(
            orderBy: ['id' => 'asc'],
            whereIn: ['id' => $validated['ids']],
            relations: ['deliveryMan', 'customer', 'details.invoiceProductNameTranslation', 'luckyWheelGifts'],
            dataLimit: 'all'
        );
        abort_if($orders->isEmpty(), 404);

        return $this->getReceiptsView(orders: $orders);
    }

    private function getReceiptsView(Collection $orders): View
    {
        return view('admin-views.order.print-receipt', [
            'receipts' => $orders->map(fn ($order) => [
                'order' => $order,
                'priceSummary' => OrderManager::getOrderTotalPriceSummary(order: $order),
            ])->all(),
            'companyName' => getWebConfig(name: 'company_name'),
            'companyPhone' => getWebConfig(name: 'company_phone'),
        ]);
    }

    public function updateStatus(Request $request, OrderStatusUpdateService $orderStatusUpdateService, OrderDeliveryPeriodService $orderDeliveryPeriodService): JsonResponse
    {
        $request->validate(['delivery_period' => OrderDeliveryPeriodService::VALIDATION_RULE]);
        $order = $this->orderRepo->getFirstWhere(params: ['id' => $request['id']]);

        if ($order['order_source'] === OrderSource::EasyOrders) {
            abort(404);
        }

        $statusResult = $orderStatusUpdateService->updateStatus(
            orderId: $request['id'],
            status: $request['order_status'],
        );
        if ($statusResult['status']) {
            $orderDeliveryPeriodService->saveOnStatusChange(orderId: $request['id'], status: $request['order_status'], deliveryPeriod: $request['delivery_period']);
        }

        return response()->json($statusResult);
    }

    public function updateAddress(Request $request): RedirectResponse
    {
        $request->validate(['location_link' => 'nullable|url|max:2000', 'floor' => 'nullable|string|max:50', 'apartment' => 'nullable|string|max:50']);
        $order = $this->orderRepo->getFirstWhere(params: ['id' => $request['order_id']], relations: ['seller.shop', 'deliveryMan']);
        $shippingAddressData = json_decode(json_encode($order['shipping_address_data']), true);
        $billingAddressData = json_decode(json_encode($order['billing_address_data']), true);
        $commonAddressData = [
            'contact_person_name' => $request['name'],
            'phone' => $request['phone_number'],
            'country' => $request['country'],
            'city' => $request['city'],
            'zip' => $request['zip'],
            'address' => $request['address'],
            'latitude' => $request['latitude'],
            'longitude' => $request['longitude'],
            'updated_at' => now(),
        ];

        if ($request['address_type'] == 'shipping') {
            $commonAddressData['floor'] = filled($request['floor']) ? trim($request['floor']) : null;
            $commonAddressData['apartment'] = filled($request['apartment']) ? trim($request['apartment']) : null;
            $commonAddressData['location_link'] = filled($request['location_link']) ? trim($request['location_link']) : null;
            $shippingAddressData = array_merge($shippingAddressData, $commonAddressData);
        } elseif ($request['address_type'] == 'billing') {
            $billingAddressData = array_merge($billingAddressData, $commonAddressData);
        }

        $updateData = [];
        if ($request['address_type'] == 'shipping') {
            $updateData['shipping_address_data'] = json_encode($shippingAddressData);
        } elseif ($request['address_type'] == 'billing') {
            $updateData['billing_address_data'] = json_encode($billingAddressData);
        }

        if (!empty($updateData)) {
            $this->orderRepo->update(id: $request['order_id'], data: $updateData);
        }

        if ($order->seller_is == 'seller') {
            OrderStatusEvent::dispatch('order_edit_message', 'seller', $order);
        }

        if ($order->delivery_type == 'self_delivery' && $order->delivery_man_id) {
            OrderStatusEvent::dispatch('order_edit_message', 'delivery_man', $order);
        }

        ToastMagic::success(translate('successfully_updated'));
        return back();
    }

    public function updateScheduledFor(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:orders,id',
            'scheduled_for' => 'nullable|date_format:Y-m-d',
        ]);

        $this->orderRepo->update(id: $validated['order_id'], data: ['scheduled_for' => $validated['scheduled_for'] ?? null]);

        return response()->json(['status' => true, 'message' => translate('successfully_updated')]);
    }

    public function updateDeliveryPeriod(Request $request, OrderDeliveryPeriodService $orderDeliveryPeriodService): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:orders,id',
            'delivery_period' => OrderDeliveryPeriodService::VALIDATION_RULE,
        ]);

        $orderDeliveryPeriodService->update(orderId: $validated['order_id'], deliveryPeriod: $validated['delivery_period'] ?? null);

        return response()->json(['status' => true, 'message' => translate('successfully_updated')]);
    }

    public function updateGovernorate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => 'required|exists:orders,id',
            'governorate' => ['nullable', Rule::in(Order::getAssignableGovernorates())],
        ]);

        $governorate = $validated['governorate'] ?? null;
        $area = $this->orderRepo->getFirstWhere(params: ['id' => $validated['order_id']])?->area;
        $this->orderRepo->update(id: $validated['order_id'], data: [
            'governorate' => $governorate,
            'area' => in_array($area, Order::getGovernorateAreas(governorate: $governorate), true) ? $area : null,
        ]);

        return response()->json(['status' => true, 'message' => translate('successfully_updated')]);
    }

    public function updateDeliverInfo(Request $request): RedirectResponse
    {
        $updateData = [
            'delivery_type' => 'third_party_delivery',
            'delivery_service_name' => $request['delivery_service_name'],
            'third_party_delivery_tracking_id' => $request['third_party_delivery_tracking_id'],
            'delivery_man_id' => null,
            'deliveryman_charge' => 0,
            'expected_delivery_date' => null,
        ];
        $this->orderRepo->update(id: $request['order_id'], data: $updateData);

        ToastMagic::success(translate('updated_successfully'));
        return back();
    }

    public function addDeliveryMan(string|int $order_id, string|int $delivery_man_id, DeliveryManAssignmentService $deliveryManAssignmentService): JsonResponse
    {
        if ($delivery_man_id == 0) {
            return response()->json([], 401);
        }

        $deliveryManAssignmentService->assignDeliveryMan(orderId: $order_id, deliveryManId: $delivery_man_id, assignedById: auth('admin')->id() ?? 0);

        return response()->json(['status' => true], 200);
    }

    public function updateAmountDate(Request $request): JsonResponse
    {
        $userId = 0;
        $status = $this->orderRepo->updateAmountDate(request: $request, userId: $userId, userType: 'admin');
        $order = $this->orderRepo->getFirstWhere(params: ['id' => $request['order_id']], relations: ['customer', 'deliveryMan']);

        $fieldName = $request['field_name'];
        $message = '';
        if ($fieldName == 'expected_delivery_date') {
            OrderStatusEvent::dispatch('expected_delivery_date', 'delivery_man', $order);
            $message = translate("expected_delivery_date_added_successfully");

        } elseif ($fieldName == 'deliveryman_charge') {
            OrderStatusEvent::dispatch('delivery_man_charge', 'delivery_man', $order);
            $message = translate("deliveryman_charge_added_successfully");
        }

        return response()->json(['status' => $status, 'message' => $message], $status ? 200 : 403);
    }

    public function getCustomers(Request $request): JsonResponse
    {
        $allCustomer = ['id' => 'all', 'text' => 'All Customer'];
        $customers = $this->customerRepo->getCustomerNameList(request: $request)->toArray();
        array_unshift($customers, $allCustomer);

        return response()->json($customers);
    }

    public function updatePaymentStatus(Request $request, OrderStatusUpdateService $orderStatusUpdateService): JsonResponse
    {
        $order = $this->orderRepo->getFirstWhere(params: ['id' => $request['id']]);

        if ($order['order_source'] === OrderSource::EasyOrders) {
            abort(404);
        }

        return response()->json($orderStatusUpdateService->updatePaymentStatus(
            orderId: $request['id'],
            paymentStatus: $request['payment_status'],
        ));
    }

    public function filterInHouseOrder(): RedirectResponse
    {
        if (session()->has('show_inhouse_orders') && session('show_inhouse_orders') == 1) {
            session()->put('show_inhouse_orders', 0);
        } else {
            session()->put('show_inhouse_orders', 1);
        }
        return back();
    }

    public function uploadDigitalFileAfterSell(UploadDigitalFileAfterSellRequest $request): RedirectResponse
    {
        $orderDetails = $this->orderDetailRepo->getFirstWhere(['id' => $request['order_id']]);
        $digitalFileAfterSell = $this->updateFile(dir: 'product/digital-product/', oldImage: $orderDetails['digital_file_after_sell'], format: $request['digital_file_after_sell']->getClientOriginalExtension(), image: $request->file('digital_file_after_sell'), fileType: 'file');

        if ($this->orderDetailRepo->update(id: $orderDetails['id'], data: ['digital_file_after_sell' => $digitalFileAfterSell])) {
            ToastMagic::success(translate('digital_file_upload_successfully'));
        } else {
            ToastMagic::error(translate('digital_file_upload_failed'));
        }
        return back();
    }

    public function getSearchEditOrderProductsView(Request $request): JsonResponse
    {
        $searchValue = $request['searchValue'] ?? null;
        $products = $this->productRepo->getListWithScope(
            orderBy: ['id' => 'desc'],
            searchValue: $searchValue,
            scope: "active",
            filters: ['added_by' => 'in_house'],
            relations: ['brand', 'category', 'seller.shop'],
            dataLimit: 'all');

        return response()->json([
            'count' => $products->count(),
            'result' => view('admin-views.order.partials._search-product', compact('products'))->render(),
        ]);
    }

    public function getEditOrderProductModalView(Request $request): JsonResponse
    {
        $productSubtotal = $cartItems['productSubtotal'] ?? 0;
        $product = $this->productRepo->getFirstWhereWithCount(
            params: ['id' => $request['product_id']],
            withCount: ['reviews'],
            relations: ['brand', 'category', 'rating', 'tags', 'digitalVariation', 'clearanceSale' => function ($query) {
                return $query->active();
            }],
        );
        $productAuthorIds = $this->productService->getProductAuthorsInfo(product: $product)['ids'];
        $digitalProductAuthors = $this->authorRepo->getListWhere(dataLimit: 'all');
        $productPublishingHouseIds = $this->productService->getProductPublishingHouseInfo(product: $product)['ids'];
        $publishingHouseRepo = $this->publishingHouseRepo->getListWhere(dataLimit: 'all');
        return response()->json([
            'htmlView' => view('admin-views.order.partials._quick-view', compact('product', 'digitalProductAuthors', 'productAuthorIds', 'productPublishingHouseIds', 'publishingHouseRepo', 'productSubtotal'))->render(),
        ]);
    }

}
