<?php

namespace App\Services;

use App\Enums\AppPromotionCustomerStatus;
use App\Models\AppPromotionCustomer;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The customers the admins tell about the customer app on WhatsApp, a few new ones a day while its free delivery offer runs.
 */
class AppPromotionService
{
    public const TABS = ['today', 'messaged', 'ordered'];

    /** Written before the name in the message, by how customers write their title. */
    private const TITLES = [
        'د' => 'د.', 'دكتور' => 'د.', 'دكتورة' => 'د.', 'دكتوره' => 'د.', 'dr' => 'د.',
        'م' => 'م.', 'مهندس' => 'م.', 'المهندس' => 'م.',
        'مدام' => 'مدام', 'أ' => 'أ.', 'ا' => 'أ.', 'استاذ' => 'أ.', 'أستاذ' => 'أ.', 'الأستاذ' => 'أ.',
        'المستشار' => 'سيادة المستشار', 'لواء' => 'سيادة اللواء',
    ];

    /** Names made of two words, so the first one alone means nothing. */
    private const FIRST_HALVES = ['عبد', 'ام', 'أم', 'ابو', 'أبو', 'abd', 'abdel', 'abo', 'abu', 'om', 'el', 'al'];

    private const NOT_NAMES = ['عميل', 'عميلة', 'عميله', 'مركز', 'شركة', 'مطعم'];

    private const SHORT_NAMES = ['مي', 'طه'];

    public function __construct(
        private readonly AppFreeDeliveryOfferService $appFreeDeliveryOfferService,
        private readonly DeliveryZoneService $deliveryZoneService,
    ) {
    }

    public function isRunning(): bool
    {
        return $this->appFreeDeliveryOfferService->isRunning() && $this->deliveryZoneService->isEnabled();
    }

    public function getDailyLimit(): int
    {
        return (int)config('app_promotion.daily_limit');
    }

    public function countMessagedToday(): int
    {
        return AppPromotionCustomer::where('messaged_at', '>=', $this->getStartOfToday())->count();
    }

    /**
     * @return array{total: int, waiting: int, messaged: int, ordered: int}
     */
    public function getCounts(): array
    {
        $counts = AppPromotionCustomer::toBase()
            ->selectRaw('COUNT(*) as total, COUNT(status) as handled, COUNT(messaged_at) as messaged, COUNT(app_order_id) as ordered')
            ->first();

        return [
            'total' => (int)$counts->total,
            'waiting' => $counts->total - $counts->handled,
            'messaged' => (int)$counts->messaged,
            'ordered' => (int)$counts->ordered,
        ];
    }

    /**
     * Today's customers are only as many as can still be messaged today; those who bought more than once come first.
     *
     * @param string $tab one of self::TABS
     * @return LengthAwarePaginator<int, AppPromotionCustomer>
     */
    public function getCustomers(string $tab, int $limit, int $offset): LengthAwarePaginator
    {
        if ($tab === 'today') {
            $customers = AppPromotionCustomer::whereNull('status')
                ->orderByRaw('delivered_orders_count > 1 desc')
                ->orderByDesc('last_delivered_at')
                ->orderBy('id')
                ->limit($this->countLeftToday())
                ->get();

            return new LengthAwarePaginator(items: $customers, total: $customers->count(), perPage: max(1, $customers->count()));
        }

        return AppPromotionCustomer::whereNotNull('status')
            ->when($tab === 'ordered',
                fn (Builder $query) => $query->whereNotNull('app_order_id'),
                fn (Builder $query) => $query->whereNull('app_order_id'))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(perPage: $limit, page: $offset);
    }

    /**
     * Only one admin gets to message a waiting customer.
     *
     * @return bool false when another admin was faster, or no message may be sent now
     */
    public function markSent(AppPromotionCustomer $customer, int $adminId): bool
    {
        if ($this->countLeftToday() === 0) {
            return false;
        }

        return AppPromotionCustomer::whereKey($customer->id)->whereNull('status')->update([
            'status' => AppPromotionCustomerStatus::Sent,
            'messaged_at' => now(),
            'handled_by' => $adminId,
        ]) === 1;
    }

    /**
     * @param AppPromotionCustomerStatus|null $status null puts the customer back among the waiting ones
     */
    public function setResult(AppPromotionCustomer $customer, ?AppPromotionCustomerStatus $status, int $adminId): void
    {
        $customer->update([
            'status' => $status,
            'messaged_at' => match (true) {
                $status === null => null,
                $status->meansMessaged() => $customer->messaged_at ?? now(),
                default => $customer->messaged_at,
            },
            'handled_by' => $status === null ? null : $adminId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function formatCustomer(AppPromotionCustomer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => '0' . $customer->phone,
            'last_delivered_at' => $customer->last_delivered_at?->toIso8601String(),
            'delivered_orders_count' => $customer->delivered_orders_count,
            'status' => $customer->status?->value,
            'messaged_at' => $customer->messaged_at?->toIso8601String(),
            'app_order_id' => $customer->app_order_id,
            'message' => $this->getMessage(customer: $customer),
        ];
    }

    private function countLeftToday(): int
    {
        return $this->isRunning() ? max(0, $this->getDailyLimit() - $this->countMessagedToday()) : 0;
    }

    private function getStartOfToday(): CarbonImmutable
    {
        return CarbonImmutable::now('Africa/Cairo')->startOfDay()->setTimezone(date_default_timezone_get());
    }

    private function getMessage(AppPromotionCustomer $customer): string
    {
        $name = $this->getNameToGreet(fullName: (string)$customer->name);

        return strtr(config('app_promotion.message'), [
            '{greeting}' => $name === '' ? 'أهلًا بيك' : "أهلًا {$name}",
            '{saving}' => (string)round($this->deliveryZoneService->getGreaterCairoPrice(), 2),
        ]);
    }

    /**
     * The title and first name, or nothing when the customer wrote something that is not a name.
     */
    private function getNameToGreet(string $fullName): string
    {
        $words = preg_split('/[^\p{L}\p{M}]+/u', $fullName, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $title = count($words) > 1 ? self::TITLES[mb_strtolower($words[0])] ?? '' : '';
        if ($title !== '') {
            array_shift($words);
        }

        $firstName = $words[0] ?? '';
        if (in_array(mb_strtolower($firstName), self::FIRST_HALVES, true) && isset($words[1])) {
            $firstName .= ' ' . $words[1];
        }
        if (in_array($firstName, self::NOT_NAMES, true) || (mb_strlen($firstName) < 3 && !in_array($firstName, self::SHORT_NAMES, true))) {
            return '';
        }

        return trim($title . ' ' . (preg_match('/^[a-z]/i', $firstName) ? mb_convert_case($firstName, MB_CASE_TITLE) : $firstName));
    }
}
