<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Coupon;
use Carbon\CarbonImmutable;

/**
 * The welcome offer advertised next to the app download badges (home promo section and mobile bar).
 * The admin coupon with this code drives the amount and terms; the defaults describe the same offer
 * so the storefront still advertises it correctly before the coupon is created or after it expires.
 */
class AppPromoService
{
    public const COUPON_CODE = 'BAHR100';

    private const DEFAULT_DISCOUNT_AMOUNT = 100;

    private const DEFAULT_MINIMUM_PURCHASE = 1000;

    public function __construct(
        private readonly AppFreeDeliveryOfferService $appFreeDeliveryOfferService,
        private readonly DeliveryZoneService $deliveryZoneService,
    ) {
    }

    /**
     * Amounts are whole numbers in the shop currency; the labels are short enough for the mobile bar.
     *
     * @return array{code: string, coupon: ?Coupon, is_percentage: bool, discount_value: string, minimum_purchase: float, minimum_purchase_value: string, currency_symbol: string}
     */
    public function getOffer(): array
    {
        return once(function (): array {
            $coupon = $this->getActiveCoupon();
            $isPercentage = $coupon?->discount_type === 'percentage';
            $discountAmount = (float) ($coupon?->discount ?? self::DEFAULT_DISCOUNT_AMOUNT);
            $minimumPurchase = (float) ($coupon?->min_purchase ?? self::DEFAULT_MINIMUM_PURCHASE);

            return [
                'code' => $coupon?->code ?? self::COUPON_CODE,
                'coupon' => $coupon,
                'is_percentage' => $isPercentage,
                'discount_value' => $isPercentage ? $this->formatWholeNumber(amount: $discountAmount).'%' : $this->formatMoney(amount: $discountAmount),
                'minimum_purchase' => $minimumPurchase,
                'minimum_purchase_value' => $this->formatMoney(amount: $minimumPurchase),
                'currency_symbol' => getCurrencySymbol(currencyCode: getCurrencyCode(type: 'web'), type: 'web'),
            ];
        });
    }

    /**
     * The free delivery offer of the customer app, dressed for the New Year: only while it runs over a New Year's Eve.
     * It takes the place of the welcome coupon, which comes back by itself when the offer ends.
     *
     * @return array{year: int, saved_amount: string}|null
     */
    public function getNewYearOffer(): ?array
    {
        return once(function (): ?array {
            if (!$this->isAppDeliveryFree()) {
                return null;
            }

            $settings = $this->appFreeDeliveryOfferService->getSettings();
            $newYear = CarbonImmutable::parse($settings['end_date'])->year;
            if (CarbonImmutable::parse($settings['start_date'])->year === $newYear) {
                return null;
            }

            return [
                'year' => $newYear,
                'saved_amount' => $this->formatMoney(amount: $this->deliveryZoneService->getGreaterCairoPrice()),
            ];
        });
    }

    /**
     * What a printed receipt tells the customer about the app: the free delivery while it runs, and the shown categories with products on sale.
     *
     * @return array{is_delivery_free: bool, category_names: array<int, string>}
     */
    public function getReceiptPromotion(): array
    {
        return [
            'is_delivery_free' => $this->isAppDeliveryFree(),
            'category_names' => Category::withoutGlobalScope('translate')
                ->with(['translations' => fn ($query) => $query->where(['locale' => getDefaultLanguage(), 'key' => 'name'])])
                ->where(['position' => 0, 'home_status' => 1])
                ->whereNotIn('id', config('receipt.hidden_category_ids'))
                ->whereHas('product', fn ($query) => $query->where('status', 1))
                ->priority()
                ->get()
                ->sortBy(fn (Category $category): int => match (true) {
                    in_array($category->id, config('receipt.first_category_ids'), true) => 0,
                    in_array($category->id, config('receipt.last_category_ids'), true) => 2,
                    default => 1,
                })
                ->map(fn (Category $category): string => (string)$category->default_name)
                ->values()
                ->all(),
        ];
    }

    private function isAppDeliveryFree(): bool
    {
        return $this->appFreeDeliveryOfferService->isRunning() && $this->deliveryZoneService->isEnabled();
    }

    private function formatMoney(float $amount): string
    {
        return $this->formatWholeNumber(amount: (float) webCurrencyConverterOnlyDigit(amount: $amount));
    }

    private function formatWholeNumber(float $amount): string
    {
        return number_format($amount, fmod($amount, 1) == 0 ? 0 : 2);
    }

    private function getActiveCoupon(): ?Coupon
    {
        return Coupon::active()
            ->where('code', self::COUPON_CODE)
            ->whereIn('coupon_type', ['discount_on_purchase', 'first_order'])
            ->whereDate('start_date', '<=', now())
            ->whereDate('expire_date', '>=', now())
            ->first();
    }
}
