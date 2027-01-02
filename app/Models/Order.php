<?php

namespace App\Models;

use App\Enums\OrderSource;
use App\Models\Builders\OrderQueryBuilder;
use App\Traits\DemoMaskingTrait;
use Carbon\Carbon;
use DateTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $customer_id
 * @property bool $is_guest
 * @property string $customer_type
 * @property string $payment_status
 * @property string $order_status
 * @property string $payment_method
 * @property string $transaction_ref
 * @property string $payment_by
 * @property string $payment_note
 * @property float $order_amount
 * @property float $init_order_amount
 * @property float $total_tax_amount
 * @property string $tax_type
 * @property string $tax_model
 * @property float $paid_amount
 * @property float $bring_change_amount
 * @property string $bring_change_amount_currency
 * @property float $admin_commission
 * @property bool $is_pause
 * @property string $cause
 * @property string $shipping_address
 * @property DateTime $created_at
 * @property DateTime $updated_at
 * @property float $discount_amount
 * @property string $discount_type
 * @property string $coupon_code
 * @property string $coupon_discount_bearer
 * @property string $shipping_responsibility
 * @property int $shipping_method_id
 * @property float $shipping_cost
 * @property bool $is_shipping_free
 * @property string $order_group_id
 * @property string $verification_code
 * @property bool $verification_status
 * @property int $seller_id
 * @property string $seller_is
 * @property object $shipping_address_data
 * @property int $delivery_man_id
 * @property Carbon|null $deliveryman_assigned_at
 * @property float $deliveryman_charge
 * @property DateTime $expected_delivery_date
 * @property Carbon|null $scheduled_for
 * @property string|null $delivery_period
 * @property string|null $governorate
 * @property string|null $area
 * @property int|null $manual_rank
 * @property string $order_note
 * @property int $billing_address
 * @property object $billing_address_data
 * @property string $order_type
 * @property float $extra_discount
 * @property string $extra_discount_type
 * @property float $refer_and_earn_discount
 * @property string $free_delivery_bearer
 * @property bool $checked
 * @property string $shipping_type
 * @property string $delivery_type
 * @property string $delivery_service_name
 * @property string $third_party_delivery_tracking_id
 * @property OrderSource $order_source
 * @property string|null $external_order_id
 */
class Order extends Model
{
    use DemoMaskingTrait;

    /** Cash the delivery man holds: neither marked paid nor ordered with an online payment method. */
    public const IS_COLLECTED_IN_CASH_SQL = "payment_status <> 'paid' and coalesce(payment_method, '') in ('', 'cash_on_delivery')";

    public const OPEN_ORDER_STATUSES = ['pending', 'confirmed', 'processing', 'out_for_delivery'];

    /** Filter values next to the ready delivery times: orders with none yet, and any other time, such as a picked hour. */
    public const DELIVERY_PERIOD_NONE = 'none';

    public const DELIVERY_PERIOD_SPECIFIC = 'specific';

    private const DELIVERY_PERIOD_NEEDED_STATUSES = ['confirmed', 'processing', 'out_for_delivery'];

    protected $fillable = [
        'id',
        'customer_id',
        'is_guest',
        'customer_type',
        'payment_status',
        'order_status',
        'payment_method',
        'transaction_ref',
        'payment_by',
        'payment_note',
        'order_amount',
        'init_order_amount',
        'edit_due_amount',
        'edit_return_amount',
        'total_tax_amount',
        'tax_type',
        'tax_model',
        'paid_amount',
        'bring_change_amount',
        'bring_change_amount_currency',
        'admin_commission',
        'is_pause',
        'cause',
        'shipping_address',
        'discount_type',
        'discount_amount',
        'coupon_code',
        'coupon_discount_bearer',
        'shipping_responsibility',
        'shipping_method_id',
        'shipping_cost',
        'is_shipping_free',
        'order_group_id',
        'verification_code',
        'verification_status',
        'seller_id',
        'seller_is',
        'shipping_address_data',
        'delivery_man_id',
        'deliveryman_assigned_at',
        'deliveryman_charge',
        'expected_delivery_date',
        'scheduled_for',
        'delivery_period',
        'governorate',
        'area',
        'manual_rank',
        'order_note',
        'billing_address',
        'billing_address_data',
        'order_type',
        'extra_discount',
        'extra_discount_type',
        'refer_and_earn_discount',
        'free_delivery_bearer',
        'checked',
        'shipping_type',
        'delivery_type',
        'delivery_service_name',
        'third_party_delivery_tracking_id',
        'edited_status',
        'order_source',
        'external_order_id',
        'updated_at'
    ];

    protected $casts = [
        'customer_id' => 'integer',
        'is_guest' => 'boolean',
        'scheduled_for' => 'date:Y-m-d',
        'manual_rank' => 'integer',
        'customer_type' => 'string',
        'payment_status' => 'string',
        'order_status' => 'string',
        'payment_method' => 'string',
        'transaction_ref' => 'string',
        'payment_by' => 'string',
        'payment_note' => 'string',
        'order_amount' => 'float',
        'init_order_amount' => 'float',
        'total_tax_amount' => 'float',
        'tax_type' => 'string',
        'tax_model' => 'string',
        'refer_and_earn_discount' => 'float',
        'paid_amount' => 'float',
        'bring_change_amount' => 'float',
        'bring_change_amount_currency' => 'string',
        'admin_commission' => 'float',
        'is_pause' => 'boolean',
        'cause' => 'string',
        'shipping_address' => 'string',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'discount_amount' => 'float',
        'discount_type' => 'string',
        'coupon_code' => 'string',
        'coupon_discount_bearer' => 'string',
        'shipping_responsibility' => 'string',
        'shipping_method_id' => 'integer',
        'shipping_cost' => 'float',
        'is_shipping_free' => 'boolean',
        'order_group_id' => 'string',
        'verification_code' => 'string',
        'verification_status' => 'boolean',
        'seller_id' => 'integer',
        'seller_is' => 'string',
        'shipping_address_data' => 'object',
        'delivery_man_id' => 'integer',
        'deliveryman_assigned_at' => 'datetime',
        'deliveryman_charge' => 'float',
        'order_note' => 'string',
        'billing_address' => 'integer',
        'billing_address_data' => 'object',
        'order_type' => 'string',
        'extra_discount' => 'float',
        'extra_discount_type' => 'string',
        'free_delivery_bearer' => 'string',
        'checked' => 'boolean',
        'shipping_type' => 'string',
        'delivery_type' => 'string',
        'delivery_service_name' => 'string',
        'third_party_delivery_tracking_id' => 'string',
        'edited_status' => 'integer',
        'order_source' => OrderSource::class,
    ];


    public function details(): HasMany
    {
        return $this->hasMany(OrderDetail::class)->orderBy('seller_id', 'ASC');
    }

    public function freeGifts(): HasMany
    {
        return $this->hasMany(OrderFreeGift::class, 'order_id')->orderBy('id');
    }

    public function luckyWheelGifts(): HasMany
    {
        return $this->hasMany(LuckyWheelWonGift::class, 'order_id')->orderBy('id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }

    public function sellerName(): HasOne
    {
        return $this->hasOne(OrderDetail::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function shipping(): BelongsTo
    {
        return $this->belongsTo(ShippingMethod::class, 'shipping_method_id');
    }

    public function shippingAddress(): BelongsTo
    {
        return $this->belongsTo(ShippingAddress::class, 'shipping_address');
    }

    public function billingAddress(): BelongsTo
    {
        return $this->belongsTo(ShippingAddress::class, 'billing_address');
    }

    public function deliveryMan(): BelongsTo
    {
        return $this->belongsTo(DeliveryMan::class, 'delivery_man_id');
    }

    /* delivery_man_review -> deliveryManReview */
    public function deliveryManReview(): HasOne
    {
        return $this->hasOne(Review::class, 'order_id')->whereNotNull('delivery_man_id');
    }

    /* order_transaction -> orderTransaction */
    public function orderTransaction(): HasOne
    {
        return $this->hasOne(OrderTransaction::class, 'order_id');
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_code', 'code');
    }

    /**
     * Open orders the customer asked to receive on a later day that has not come yet.
     * On their day they leave the postponed filter; the date is kept for the card hint.
     *
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    public function getFreeDeliveryDiscount(): float
    {
        return $this['extra_discount_type'] === 'free_shipping_over_order_amount' ? (float)$this['extra_discount'] : 0;
    }

    /**
     * What the customer pays for delivery: free delivery keeps the full shipping cost on the order and takes it off as a discount.
     */
    public function getChargedShippingCost(): float
    {
        return max(0, (float)$this['shipping_cost'] - $this->getFreeDeliveryDiscount());
    }

    public function scopePostponed(Builder $query): Builder
    {
        return $query->whereDate('scheduled_for', '>', now(config('order_regions.timezone'))->toDateString())
            ->whereIn('order_status', self::OPEN_ORDER_STATUSES);
    }

    /**
     * Orders delivered inside the period: by the day they were marked delivered, or their last update when that was never recorded.
     */
    public function scopeDeliveredBetween(Builder $query, Carbon $dateFrom, Carbon $dateTo): Builder
    {
        return $query->where('order_status', 'delivered')
            ->where(function (Builder $query) use ($dateFrom, $dateTo) {
                $query->whereIn('id', OrderStatusHistory::where('status', 'delivered')->whereDate('created_at', '>=', $dateFrom)->whereDate('created_at', '<=', $dateTo)->select('order_id'))
                    ->orWhere(fn (Builder $query) => $query
                        ->whereNotIn('id', OrderStatusHistory::where('status', 'delivered')->select('order_id'))
                        ->whereDate('updated_at', '>=', $dateFrom)
                        ->whereDate('updated_at', '<=', $dateTo));
            });
    }

    /**
     * Hides postponed orders: in the delivery app they are listed only under Postponed until their day comes.
     *
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    public function scopeWithoutPostponed(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNull('scheduled_for')
            ->orWhereDate('scheduled_for', '<=', now(config('order_regions.timezone'))->toDateString())
            ->orWhereNotIn('order_status', self::OPEN_ORDER_STATUSES));
    }

    /**
     * Orders promised at a delivery time: a ready choice, any other time, or, for DELIVERY_PERIOD_NONE,
     * the confirmed orders still waiting for one.
     *
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    public function scopeInDeliveryPeriod(Builder $query, string $deliveryPeriod): Builder
    {
        return match ($deliveryPeriod) {
            self::DELIVERY_PERIOD_NONE => $query->whereNull('delivery_period')->whereIn('order_status', self::DELIVERY_PERIOD_NEEDED_STATUSES),
            self::DELIVERY_PERIOD_SPECIFIC => $query->whereNotNull('delivery_period')->whereNotIn('delivery_period', array_keys(config('order_contact.delivery_periods'))),
            default => $query->where('delivery_period', $deliveryPeriod),
        };
    }

    /**
     * Open orders postponed to today (Cairo day).
     *
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    public function scopePostponedToToday(Builder $query): Builder
    {
        return $query->whereDate('scheduled_for', now(config('order_regions.timezone'))->toDateString())
            ->whereIn('order_status', self::OPEN_ORDER_STATUSES);
    }

    /**
     * Orders arranged by staff come first by their rank; the rest keep the order of the query.
     *
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    public function scopeManuallyRanked(Builder $query, bool $onlyOpen = false): Builder
    {
        if (!$onlyOpen) {
            return $query->orderByRaw('manual_rank is null')->orderBy('manual_rank');
        }

        // Finished orders keep the rank they had, which no longer says anything.
        $openStatuses = implode(', ', array_fill(0, count(self::OPEN_ORDER_STATUSES), '?'));
        $openRank = "case when order_status in ({$openStatuses}) then manual_rank end";

        return $query->orderByRaw("{$openRank} is null", self::OPEN_ORDER_STATUSES)->orderByRaw($openRank, self::OPEN_ORDER_STATUSES);
    }

    /**
     * Cairo and Giza: delivered directly, their orders are assigned an area.
     *
     * @return array<int, string>
     */
    public static function getGreaterCairoGovernorates(): array
    {
        return array_keys(config('order_regions.greater_cairo'));
    }

    /**
     * Every governorate an order can be assigned to: Cairo and Giza first, then the others.
     *
     * @return array<int, string>
     */
    public static function getAssignableGovernorates(): array
    {
        return [...self::getGreaterCairoGovernorates(), ...config('order_regions.governorates')];
    }

    /**
     * @return array<int, string> the areas of Cairo or Giza; empty for the other governorates
     */
    public static function getGovernorateAreas(?string $governorate): array
    {
        return config('order_regions.greater_cairo')[$governorate] ?? [];
    }

    /**
     * Orders the admin or customer service assigned to a governorate outside Cairo and Giza.
     *
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    public function scopeGovernorate(Builder $query): Builder
    {
        return $query->whereIn('governorate', config('order_regions.governorates'));
    }

    /**
     * Hides governorate orders being prepared or delivered: in the delivery app they are listed only under Governorates.
     * Pending ones stay in the main list too, so staff confirm them with the rest. Once delivered, canceled, returned or failed they show again under their status.
     * Cairo and Giza orders always stay in the main list.
     *
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    public function scopeWithoutOpenGovernorateOrders(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNotIn('order_status', array_diff(self::OPEN_ORDER_STATUSES, ['pending']))
            ->orWhereNull('governorate')
            ->orWhereIn('governorate', self::getGreaterCairoGovernorates()));
    }

    /**
     * Orders packed in one of the warehouses of config order_regions.packing_warehouses.
     *
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    public function scopePackedIn(Builder $query, string $packingWarehouse): Builder
    {
        $warehouseGovernorates = config('order_regions.packing_warehouses');
        $governorates = $warehouseGovernorates[$packingWarehouse] ?? [];

        return $governorates
            ? $query->whereIn('governorate', $governorates)
            : $query->where(fn (Builder $query) => $query->whereNull('governorate')
                ->orWhereNotIn('governorate', array_merge(...array_values($warehouseGovernorates))));
    }

    /* order_status_history -> orderStatusHistory */
    public function orderStatusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    /* order_details -> orderDetails */
    public function orderDetails(): HasMany
    {
        return $this->hasMany(OrderDetail::class, 'order_id');
    }

    public function refundRequest(): HasOne
    {
        return $this->hasOne(RefundRequest::class, 'order_id');
    }

    /* offline_payments -> offlinePayments */
    public function offlinePayments(): BelongsTo
    {
        return $this->belongsTo(OfflinePayments::class, 'id', 'order_id');
    }

    /* verification_images -> verificationImages */
    public function verificationImages(): HasMany
    {
        return $this->hasMany(OrderDeliveryVerification::class, 'order_id');
    }

    /** Transfer screenshots uploaded when the order was marked paid online. */
    public function paymentProofs(): HasMany
    {
        return $this->hasMany(OrderPaymentProof::class, 'order_id')->latest('id');
    }

    public function orderEditHistory()
    {
        return $this->hasMany(OrderEditHistory::class, 'order_id');
    }

    public function latestEditHistory(): HasOne
    {
        return $this->hasOne(OrderEditHistory::class, 'order_id')
            ->where(function ($query) {
                $query->where('order_due_amount', '>', 0)
                    ->orWhere('order_return_amount', '>', 0);
            })
            ->when(($this->edit_due_amount <= 0) || ($this->edit_return_amount <= 0),
                function ($query) {
                    $query->where(function ($q) {
                        $q->whereIn('order_due_payment_status', ['paid', 'unpaid'])
                            ->orWhereIn('order_return_payment_status', ['pending', 'returned']);
                    });
                }
            )
            ->latest('id');
    }


    public function getBillingAddressDataAttribute($value)
    {
        if (empty((array) $value)) {
            return null;
        }
        $decoded = is_string($value) ? json_decode($value) : $value;
        return empty((array) $decoded) ? null : $decoded;
    }

    public function getShippingAddressDataAttribute($value)
    {
        if (empty((array) $value)) {
            return null;
        }
        $decoded = is_string($value) ? json_decode($value) : $value;
        return empty((array) $decoded) ? null : $decoded;
    }


    protected static function boot(): void
    {
        parent::boot();
        //static::addGlobalScope(new RememberScope);
    }

    /**
     * Updates go through OrderQueryBuilder, which logs who changed which order field.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    public function newEloquentBuilder($query): OrderQueryBuilder
    {
        return new OrderQueryBuilder($query);
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(OrderActivityLog::class)->latest('id');
    }
}
