<?php

namespace App\Services;

use App\Enums\AdsBalanceLevel;
use App\Enums\DeliveryManAppRole;
use App\Enums\OrderFollowUpReason;
use App\Enums\OrderSource;
use App\Models\AdsBalanceMonitor;
use App\Models\DeliveryMan;
use App\Models\DeliveryManDevice;
use App\Models\LateDeliveryAlert;
use App\Models\Order;
use App\Traits\PushNotificationTrait;
use App\Utils\OrderManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Push notifications for the admin and customer service accounts of the delivery man app.
 */
class StaffNotificationService
{
    use PushNotificationTrait;

    public const NEW_ORDER_TYPE = 'staff_new_order';
    public const POSTPONED_TODAY_TYPE = 'staff_postponed_today';
    public const GOVERNORATE_BATCHES_TYPE = 'admin_governorate_batches';
    public const HIGH_VALUE_ORDERS_TYPE = 'admin_high_value_orders';
    public const LATE_ORDERS_TYPE = 'admin_late_orders';
    public const LATE_ORDERS_SUMMARY_TYPE = 'admin_late_orders_summary';
    public const FOLLOW_UP_TYPE = 'staff_order_follow_up';
    public const FOLLOW_UP_SUMMARY_TYPE = 'admin_follow_up_summary';
    public const ADS_BALANCE_TYPE = 'staff_ads_balance';
    public const CASH_REMINDER_TYPE = 'staff_cash_reminder';
    public const SUPPLIER_PAYMENTS_TYPE = 'staff_supplier_payments';
    public const EXPENSES_QUESTION_TYPE = 'staff_expenses_question';
    public const ORDERS_TO_PACK_TYPE = 'staff_orders_to_pack';

    /** Channel the delivery app creates to pop up over the screen with a sound, also while the app is closed. */
    public const POP_UP_CHANNEL_ID = 'seahum_delivery';

    private const MIN_GOVERNORATE_BATCH_ORDERS = 2;
    private const HIGH_VALUE_ABOVE = 5000;
    private const MAX_LISTED_ORDERS = 20;
    private const NOT_SHIPPED_STATUSES = ['pending', 'confirmed', 'processing'];
    private const PACKING_WAREHOUSE_LABELS = [
        'cairo' => 'القاهرة',
        'alexandria' => 'الإسكندرية',
    ];
    private const STATUS_LABELS = [
        'pending' => 'لسه متأكدش',
        'confirmed' => 'مؤكد',
        'processing' => 'في التعبئة',
        'out_for_delivery' => 'خارج للتوصيل',
    ];

    /**
     * Notifies every active staff account about a newly placed order.
     * A failed push must never fail the order it reports, so errors are only logged.
     */
    public function notifyNewOrder(Order $order): void
    {
        try {
            if ($order['order_type'] && $order['order_type'] !== 'default_type') {
                return;
            }

            $data = $this->getNewOrderNotificationData(order: $order);
            foreach ($this->getStaffAccounts() as $staffAccount) {
                $this->sendPushNotificationToDeliveryManDevices(deliveryMan: $staffAccount, data: $data);
            }
        } catch (Throwable $exception) {
            Log::warning('Staff new order notification failed', ['order_id' => $order['id'], 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Tells every active staff account how many postponed orders are due today; returns that count.
     */
    public function notifyPostponedOrdersDueToday(): int
    {
        $dueTodayCount = Order::postponedToToday()
            ->where('order_type', 'default_type')
            ->count();
        if ($dueTodayCount === 0) {
            return 0;
        }

        $data = [
            'title' => 'أوردرات مؤجلة لليوم',
            'description' => $dueTodayCount . ' أوردر مؤجل لتاريخ النهارده',
            'image' => '',
            'order_id' => 0,
            'type' => self::POSTPONED_TODAY_TYPE,
        ];
        $this->sendToAccounts(accounts: $this->getStaffAccounts(), data: $data);

        return $dueTodayCount;
    }

    /**
     * Tells the admins which governorates have enough orders to be sent together, with their number and value; returns how many governorates.
     */
    public function notifyGovernorateBatches(): int
    {
        $ordersByGovernorate = Order::governorate()
            ->where('order_type', 'default_type')
            ->whereIn('order_status', self::NOT_SHIPPED_STATUSES)
            ->get(['id', 'governorate', 'order_status', 'order_source', 'order_amount', 'shipping_cost'])
            ->groupBy('governorate')
            ->filter(fn (Collection $orders) => $orders->count() >= self::MIN_GOVERNORATE_BATCH_ORDERS)
            ->sortByDesc(fn (Collection $orders) => $orders->count());
        if ($ordersByGovernorate->isEmpty()) {
            return 0;
        }

        $this->sendToAccounts(accounts: $this->getStaffAccounts(roles: [DeliveryManAppRole::Admin]), data: [
            'title' => '📍 محافظات فيها أوردرين أو أكتر: ' . $ordersByGovernorate->count(),
            'description' => $ordersByGovernorate->map(function (Collection $orders, string $governorate) {
                $unconfirmedCount = $orders->where('order_status', 'pending')->count();
                return $governorate . ': ' . $orders->count() . ' أوردر • ' . $this->formatMoney(amount: $orders->sum(fn (Order $order) => $this->getTotalWithShipping(order: $order)))
                    . ($unconfirmedCount > 0 ? ' (' . $unconfirmedCount . ' لسه متأكدش)' : '');
            })->implode("\n"),
            'image' => '',
            'order_id' => 0,
            'type' => self::GOVERNORATE_BATCHES_TYPE,
        ]);

        return $ordersByGovernorate->count();
    }

    /**
     * Lists to the admins the big orders, from anywhere, that are not delivered yet; returns how many.
     */
    public function notifyHighValueOpenOrders(): int
    {
        $orders = Order::where('order_type', 'default_type')
            ->whereIn('order_status', Order::OPEN_ORDER_STATUSES)
            ->get(['id', 'governorate', 'order_status', 'order_source', 'order_amount', 'shipping_cost'])
            ->filter(fn (Order $order) => $this->getTotalWithShipping(order: $order) > self::HIGH_VALUE_ABOVE)
            ->sortByDesc(fn (Order $order) => $this->getTotalWithShipping(order: $order));
        if ($orders->isEmpty()) {
            return 0;
        }

        $lines = $orders->map(fn (Order $order) => implode(' • ', array_filter([
            '#' . $order->id,
            $this->formatMoney(amount: $this->getTotalWithShipping(order: $order)),
            $order->governorate,
            self::STATUS_LABELS[$order->order_status] ?? null,
        ])));
        $this->sendToAccounts(accounts: $this->getStaffAccounts(roles: [DeliveryManAppRole::Admin]), data: [
            'title' => '💰 أوردرات فوق ' . number_format(self::HIGH_VALUE_ABOVE) . ' لسه متوصلتش: ' . $orders->count(),
            'description' => $this->listFirst(lines: $lines),
            'image' => '',
            'order_id' => $orders->count() === 1 ? $orders->first()->id : 0,
            'type' => self::HIGH_VALUE_ORDERS_TYPE,
        ]);

        return $orders->count();
    }

    /**
     * Tells the admins, in one push, which orders just became too late, with whom and by how long.
     *
     * @param Collection<int, LateDeliveryAlert> $lateOrders
     */
    public function notifyLateOrders(Collection $lateOrders): void
    {
        $this->sendToAccounts(accounts: $this->getStaffAccounts(roles: [DeliveryManAppRole::Admin]), data: [
            'title' => '⏰ أوردرات متأخرة: ' . $lateOrders->count(),
            'description' => $this->listFirst(lines: $lateOrders->map(fn (LateDeliveryAlert $lateOrder) => implode(' • ', [
                '#' . $lateOrder->order_id,
                $lateOrder->getDeliveryManName(),
                'متأخر ' . $this->formatDuration(minutes: (int)$lateOrder->due_at->diffInMinutes(now())),
            ]))),
            'image' => '',
            'order_id' => $lateOrders->count() === 1 ? $lateOrders->first()->order_id : 0,
            'type' => self::LATE_ORDERS_TYPE,
        ]);
    }

    /**
     * Tells the admins how many orders were late during the day and with whom.
     *
     * @param Collection<int, LateDeliveryAlert> $lateOrders
     */
    public function notifyLateOrdersSummary(Collection $lateOrders): void
    {
        $notDeliveredCount = $lateOrders->filter(fn (LateDeliveryAlert $lateOrder) => $lateOrder->order?->order_status === 'out_for_delivery')->count();
        $lines = $lateOrders->groupBy('delivery_man_id')
            ->sortByDesc(fn (Collection $courierOrders) => $courierOrders->count())
            ->map(fn (Collection $courierOrders) => $courierOrders->first()->getDeliveryManName() . ': ' . $courierOrders->count()
                . ' (' . $courierOrders->map(fn (LateDeliveryAlert $lateOrder) => '#' . $lateOrder->order_id)->implode('، ') . ')');

        $this->sendToAccounts(accounts: $this->getStaffAccounts(roles: [DeliveryManAppRole::Admin]), data: [
            'title' => '📋 ملخص التأخير النهارده: ' . $lateOrders->count() . ' أوردر' . ($notDeliveredCount > 0 ? ' (' . $notDeliveredCount . ' لسه متسلمش)' : ''),
            'description' => $this->listFirst(lines: $lines),
            'image' => '',
            'order_id' => 0,
            'type' => self::LATE_ORDERS_SUMMARY_TYPE,
        ]);
    }

    /**
     * Reminds customer service of one order whose customer should be reached out to; a wrong number is for the admins to decide on.
     */
    public function notifyFollowUp(Order $order, OrderFollowUpReason $reason, Carbon $waitingSince): void
    {
        $role = $reason === OrderFollowUpReason::WrongNumber ? DeliveryManAppRole::Admin : DeliveryManAppRole::CustomerService;
        $this->sendToAccounts(accounts: $this->getStaffAccounts(roles: [$role]), data: [
            'title' => $reason->getTitle(customerName: $this->getCustomerName(order: $order) ?: 'العميل', orderId: $order['id']),
            'description' => $reason->getDescription(waitingTime: $this->formatDuration(minutes: (int)$waitingSince->diffInMinutes(now()))),
            'image' => '',
            'order_id' => $order['id'],
            'type' => self::FOLLOW_UP_TYPE,
        ]);
    }

    /**
     * @param Collection<int, int> $forgottenOrderIds
     */
    public function notifyFollowUpSummary(int $followedCount, Collection $forgottenOrderIds): void
    {
        $this->sendToAccounts(accounts: $this->getStaffAccounts(roles: [DeliveryManAppRole::Admin]), data: [
            'title' => '📋 متابعة العملاء النهارده: اتابع ' . $followedCount . '، واتنسى ' . $forgottenOrderIds->count(),
            'description' => $forgottenOrderIds->isEmpty()
                ? 'كل الأوردرات اللي ميعادها جه اتابعت 👏'
                : 'محدش تابع: ' . $forgottenOrderIds->take(self::MAX_LISTED_ORDERS)->map(fn (int $orderId) => '#' . $orderId)->implode('، ')
                    . ($forgottenOrderIds->count() > self::MAX_LISTED_ORDERS ? ' +' . ($forgottenOrderIds->count() - self::MAX_LISTED_ORDERS) . ' كمان' : ''),
            'image' => '',
            'order_id' => 0,
            'type' => self::FOLLOW_UP_SUMMARY_TYPE,
        ]);
    }

    /**
     * @return array{title: string, description: string, image: string, order_id: int, type: string}
     */
    public function getNewOrderNotificationData(Order $order): array
    {
        $order->loadMissing('details');
        $sourceLabel = ($order['order_source'] ?? OrderSource::App)->arabicLabel();
        $totalAmount = OrderManager::getOrderTotalPriceSummary(order: $order)['totalAmount'];
        $total = number_format(usdToDefaultCurrency(amount: $totalAmount), 2) . ' ' . config('order_whatsapp.currency_label');
        $customerName = $this->getCustomerName(order: $order);
        $isOutsideGreaterCairo = in_array($order['governorate'], config('order_regions.governorates'), true);

        return [
            'title' => 'طلب جديد #' . $order['id'] . ($isOutsideGreaterCairo ? ' 📍 ' . $order['governorate'] : ''),
            'description' => implode(' • ', array_filter([$sourceLabel, $total, $customerName])),
            'image' => '',
            'order_id' => $order['id'],
            'type' => self::NEW_ORDER_TYPE,
        ];
    }

    /**
     * One account failing to receive the push must not keep it from the others, so errors are only logged.
     */
    private function sendToAccounts(Collection $accounts, array $data): void
    {
        foreach ($accounts as $account) {
            try {
                $this->sendPushNotificationToDeliveryManDevices(deliveryMan: $account, data: $data);
            } catch (Throwable $exception) {
                Log::warning('Staff notification failed', ['type' => $data['type'], 'delivery_man_id' => $account['id'], 'error' => $exception->getMessage()]);
            }
        }
    }

    private function getCustomerName(Order $order): ?string
    {
        $shippingAddress = $order['shipping_address_data'];
        if (is_string($shippingAddress)) {
            $shippingAddress = json_decode($shippingAddress);
        }

        return $shippingAddress->contact_person_name ?? null;
    }

    /**
     * EasyOrders orders keep their shipping outside order_amount.
     */
    private function getTotalWithShipping(Order $order): float
    {
        return usdToDefaultCurrency(amount: (float)$order->order_amount + ($order->order_source === OrderSource::EasyOrders ? (float)$order->shipping_cost : 0));
    }

    /**
     * @param Collection<int, string> $lines
     */
    private function listFirst(Collection $lines): string
    {
        $hiddenCount = $lines->count() - self::MAX_LISTED_ORDERS;

        return $lines->take(self::MAX_LISTED_ORDERS)
            ->when($hiddenCount > 0, fn (Collection $listed) => $listed->push('+' . $hiddenCount . ' كمان'))
            ->implode("\n");
    }

    private function formatDuration(int $minutes): string
    {
        return implode(' و', array_filter([
            $minutes >= 60 ? intdiv($minutes, 60) . ' س' : null,
            $minutes % 60 > 0 ? $minutes % 60 . ' د' : null,
        ]));
    }

    private function formatMoney(float $amount): string
    {
        return number_format($amount) . ' ' . config('order_whatsapp.currency_label');
    }

    /**
     * @param array<int, DeliveryManAppRole> $roles
     * @return Collection<int, DeliveryMan>
     */
    private function getStaffAccounts(array $roles = [DeliveryManAppRole::Admin, DeliveryManAppRole::CustomerService]): Collection
    {
        return DeliveryMan::where(['seller_id' => 0, 'is_active' => 1])
            ->whereIn('app_role', array_column($roles, 'value'))
            ->get();
    }

    /**
     * Asks the admins whether the delivery men handed over their cash; the later it gets, the stronger the words.
     *
     * @param Collection<int, array{name: string, remaining: float}> $deliveryMen
     */
    public function notifyUnsettledCash(Collection $deliveryMen): void
    {
        $total = $this->formatMoney(amount: $deliveryMen->sum('remaining'));
        $who = $deliveryMen->count() === 1 ? $deliveryMen->first()['name'] : $deliveryMen->count() . ' مناديب';
        $hour = now(config('order_regions.timezone'))->hour;

        $this->sendToAccounts(accounts: $this->getStaffAccounts(roles: [DeliveryManAppRole::Admin]), data: [
            'title' => match (true) {
                $hour < 20 => '🚨 آخر تذكير: ' . $total . ' لسه مع ' . $who,
                $hour >= 22 => '⏰ الساعة ' . ($hour - 12) . ' ولسه ' . $total . ' مع ' . $who,
                default => '💵 استلمت ' . $total . ' من ' . $who . ' ولا لسه؟',
            },
            'description' => $this->listFirst(lines: $deliveryMen->map(fn (array $deliveryMan): string => $deliveryMan['name'] . ': ' . $this->formatMoney(amount: $deliveryMan['remaining'])))
                . "\n" . 'اضغط وأكّد الاستلام',
            'image' => '',
            'order_id' => 0,
            'type' => self::CASH_REMINDER_TYPE,
            'android_channel_id' => self::POP_UP_CHANNEL_ID,
        ]);
    }

    /**
     * @param Collection<int, array{name: string, amount: float, due_on: string}> $payments
     */
    public function notifySupplierPaymentsDue(Collection $payments, Carbon $today): void
    {
        $total = $this->formatMoney(amount: $payments->sum('amount'));
        $who = $payments->count() === 1 ? $payments->first()['name'] : $payments->count() . ' موردين';
        $getDay = fn (string $dueOn): string => match (true) {
            $dueOn < $today->toDateString() => 'متأخر من ' . Carbon::parse($dueOn)->format('d/m'),
            $dueOn === $today->toDateString() => 'النهارده',
            default => 'بكرة',
        };

        $this->sendToAccounts(accounts: $this->getStaffAccounts(roles: [DeliveryManAppRole::Admin]), data: [
            'title' => '🧾 ميعاد دفع ' . $total . ' لـ ' . $who,
            'description' => $this->listFirst(lines: $payments->map(fn (array $payment): string => $payment['name'] . ': ' . $this->formatMoney(amount: $payment['amount']) . ' (' . $getDay($payment['due_on']) . ')')),
            'image' => '',
            'order_id' => 0,
            'type' => self::SUPPLIER_PAYMENTS_TYPE,
            'android_channel_id' => self::POP_UP_CHANNEL_ID,
        ]);
    }

    /**
     * @param array<string, int> $ordersByWarehouse Keyed as in config order_regions.packing_warehouses.
     */
    public function notifyOrdersToPack(array $ordersByWarehouse): void
    {
        $this->sendToAccounts(accounts: $this->getStaffAccounts(roles: [DeliveryManAppRole::Admin]), data: [
            'title' => '📦 لسه في التعبئة والتغليف: ' . array_sum($ordersByWarehouse) . ' أوردر',
            'description' => collect($ordersByWarehouse)
                ->filter()
                ->map(fn (int $ordersCount, string $warehouse): string => 'مخزن ' . (self::PACKING_WAREHOUSE_LABELS[$warehouse] ?? $warehouse) . ': ' . $ordersCount)
                ->implode("\n"),
            'image' => '',
            'order_id' => 0,
            'type' => self::ORDERS_TO_PACK_TYPE,
            'android_channel_id' => self::POP_UP_CHANNEL_ID,
        ]);
    }

    /**
     * @param array{account: DeliveryMan, count: int, total: float, custody: float, receipts: int} $spender
     */
    public function askAboutExpenses(array $spender): void
    {
        $this->sendToAccounts(accounts: collect([$spender['account']]), data: [
            'title' => $spender['count'] === 0
                ? '🧾 ما سجّلتش مصاريف النهارده، صرفت حاجة؟'
                : '🧾 سجّلت النهارده مصاريف بـ ' . $this->formatMoney(amount: $spender['total']) . ' (عددها ' . $spender['count'] . ')، فيه حاجة ناقصة؟',
            'description' => implode("\n", array_filter([
                $spender['receipts'] > 0 ? 'إيصالات مستنية تكمّلها: ' . $spender['receipts'] : null,
                $spender['custody'] > 0 ? 'المفروض فاضل معاك من العهدة ' . $this->formatMoney(amount: $spender['custody']) : null,
                $spender['custody'] < 0 ? 'صرفت من جيبك ' . $this->formatMoney(amount: -$spender['custody']) . ' زيادة عن العهدة' : null,
                'اضغط وسجّل اللي ناقص',
            ])),
            'image' => '',
            'order_id' => 0,
            'type' => self::EXPENSES_QUESTION_TYPE,
            'android_channel_id' => self::POP_UP_CHANNEL_ID,
        ]);
    }

    /**
     * Returns how many admin phones received the alert.
     */
    public function notifyLowAdsBalance(AdsBalanceMonitor $monitor): int
    {
        $currency = $monitor->currency === 'EGP' ? config('order_whatsapp.currency_label') : $monitor->currency;
        $remaining = number_format($monitor->getRemainingBalance()) . ' ' . $currency;
        $isEmpty = floor($monitor->getRemainingBalance()) <= 0;
        $hoursLeft = $monitor->getHoursLeft();

        return $this->pushAdsBalanceToAdmins(
            title: match (true) {
                $isEmpty => 'رصيد الإعلانات خلص',
                $monitor->getCurrentLevel() === AdsBalanceLevel::Urgent => 'اشحن رصيد الإعلانات دلوقتي: فاضل ' . $remaining,
                default => 'رصيد الإعلانات قرب يخلص: فاضل ' . $remaining,
            },
            description: match (true) {
                $isEmpty => 'اشحن دلوقتي عشان الإعلانات ترجع تشتغل',
                $hoursLeft === null => 'اشحن قبل ما الإعلانات تقف',
                $hoursLeft < 1 => 'يكفي حوالي ' . max(1, (int)round($hoursLeft * 60)) . ' دقيقة بسرعة الصرف الحالية',
                default => 'يكفي حوالي ' . number_format($hoursLeft, 1) . ' ساعة بسرعة الصرف الحالية',
            },
        );
    }

    public function notifyAdsBalanceCheckFailed(string $reason): int
    {
        return $this->pushAdsBalanceToAdmins(
            title: 'متابعة رصيد الإعلانات واقفة',
            description: 'مش هتوصلك تنبيهات الرصيد لحد ما تتصلح: ' . $reason,
        );
    }

    public function sendAdsBalanceTest(): int
    {
        return $this->pushAdsBalanceToAdmins(
            title: 'تجربة تنبيه رصيد الإعلانات',
            description: 'هيوصلك إشعار زي ده لما الرصيد يقرب يخلص',
        );
    }

    public function getAdminDevicesCount(): int
    {
        return DeliveryManDevice::whereIn('delivery_man_id', $this->getStaffAccounts(roles: [DeliveryManAppRole::Admin])->pluck('id'))
            ->whereNotNull('fcm_token')
            ->where('fcm_token', '!=', '')
            ->distinct()
            ->count('fcm_token');
    }

    private function pushAdsBalanceToAdmins(string $title, string $description): int
    {
        $data = [
            'title' => $title,
            'description' => $description,
            'image' => '',
            'order_id' => 0,
            'type' => self::ADS_BALANCE_TYPE,
            'android_channel_id' => self::POP_UP_CHANNEL_ID,
        ];
        $deliveredCount = 0;
        foreach ($this->getStaffAccounts(roles: [DeliveryManAppRole::Admin]) as $adminAccount) {
            try {
                $deliveredCount += $this->countDeliveredPushesToDeliveryManDevices(deliveryMan: $adminAccount, data: $data);
            } catch (Throwable $exception) {
                Log::warning('Ads balance notification failed', ['delivery_man_id' => $adminAccount['id'], 'error' => $exception->getMessage()]);
            }
        }

        return $deliveredCount;
    }
}
