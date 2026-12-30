<?php

namespace App\Services;

use App\Enums\CashMovementKind;
use App\Enums\CashPlace;
use App\Enums\OrderSource;
use App\Models\CashMovement;
use App\Models\DeliveryMan;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The shop's money per place: what came in, what left, and the cash the delivery men hand over every day.
 */
class CashBoxService
{
    private const REMINDER_DAY_ENDS_AT_HOUR = 5;

    private const IS_COLLECTED_BY_DELIVERY_MAN = "payment_status <> 'paid' and coalesce(payment_method, '') in ('', 'cash_on_delivery')";

    /**
     * @return array<string, float> Balance per place.
     */
    public function getBalances(): array
    {
        $movements = CashMovement::toBase()->selectRaw('place, sum(amount) as total')->groupBy('place')->pluck('total', 'place');
        $expenses = Expense::whereNotNull('paid_from')->toBase()->selectRaw('paid_from, sum(amount) as total')->groupBy('paid_from')->pluck('total', 'paid_from');

        return collect(CashPlace::cases())
            ->mapWithKeys(fn (CashPlace $place): array => [$place->value => round((float)($movements[$place->value] ?? 0) - (float)($expenses[$place->value] ?? 0), 2)])
            ->all();
    }

    /**
     * Everything that moved in a period, latest first, the expenses paid from the cash box among it.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getStatement(Carbon $dateFrom, Carbon $dateTo): Collection
    {
        $movements = CashMovement::whereDate('moved_on', '>=', $dateFrom->toDateString())->whereDate('moved_on', '<=', $dateTo->toDateString())->get();
        $expenses = Expense::spentBetween(dateFrom: $dateFrom, dateTo: $dateTo)->whereNotNull('paid_from')->get();
        $supplierNames = Supplier::withTrashed()->whereIn('id', $movements->pluck('supplier_id')->filter())->pluck('name', 'id');
        $unconfirmedOrderIds = Order::whereIn('id', $movements->pluck('order_id')->filter())->where('payment_status', '<>', 'paid')->pluck('id')->all();
        $names = $this->getNames(ids: [...$movements->pluck('delivery_man_id'), ...$movements->pluck('created_by'), ...$expenses->pluck('staff_id'), ...$expenses->pluck('created_by')]);

        return $movements->toBase()->map(fn (CashMovement $movement): array => [
            'id' => $movement->id,
            'kind' => $movement->kind->value,
            'category' => null,
            'place' => $movement->place->value,
            'amount' => $movement->amount,
            'date' => $movement->moved_on->toDateString(),
            'note' => $movement->note,
            'person' => $names[$movement->delivery_man_id] ?? $supplierNames[$movement->supplier_id] ?? null,
            'order_id' => $movement->order_id,
            'is_unconfirmed' => in_array($movement->order_id, $unconfirmedOrderIds, true),
            'collected_for' => $movement->collected_for?->toDateString(),
            'counted_amount' => $movement->counted_amount,
            'recorded_by' => $names[$movement->created_by] ?? null,
            'recorded_at' => $movement->created_at->toDateTimeString(),
        ])->concat($expenses->toBase()->map(fn (Expense $expense): array => [
            'id' => $expense->id,
            'kind' => 'expense',
            'category' => $expense->category->value,
            'place' => $expense->paid_from->value,
            'amount' => -$expense->amount,
            'date' => $expense->spent_on->toDateString(),
            'note' => $expense->note,
            'person' => $names[$expense->staff_id] ?? null,
            'order_id' => null,
            'is_unconfirmed' => false,
            'collected_for' => null,
            'counted_amount' => null,
            'recorded_by' => $names[$expense->created_by] ?? null,
            'recorded_at' => $expense->created_at->toDateTimeString(),
        ]))->sortBy([['date', 'desc'], ['recorded_at', 'desc'], ['id', 'desc']])->values();
    }

    public function record(CashMovementKind $kind, CashPlace $place, float $amount, string $movedOn, ?string $note, ?int $createdBy): void
    {
        CashMovement::create([
            'kind' => $kind,
            'place' => $place,
            'amount' => $kind === CashMovementKind::Withdrawal ? -$amount : $amount,
            'moved_on' => $movedOn,
            'note' => $note,
            'created_by' => $createdBy,
        ]);
    }

    public function transfer(CashPlace $from, CashPlace $to, float $amount, string $movedOn, ?string $note, ?int $createdBy): void
    {
        $transferKey = (string)Str::uuid();
        DB::transaction(function () use ($from, $to, $amount, $movedOn, $note, $createdBy, $transferKey): void {
            foreach ([[$from, -$amount], [$to, $amount]] as [$place, $signedAmount]) {
                CashMovement::create([
                    'kind' => CashMovementKind::Transfer,
                    'place' => $place,
                    'amount' => $signedAmount,
                    'moved_on' => $movedOn,
                    'note' => $note,
                    'transfer_key' => $transferKey,
                    'created_by' => $createdBy,
                ]);
            }
        });
    }

    /**
     * The closing of a day: the balance becomes what was really counted, and the difference stays on record.
     *
     * @return float What was counted less what should have been there.
     */
    public function count(CashPlace $place, float $countedAmount, string $countedOn, ?string $note, ?int $createdBy): float
    {
        $this->syncOnlinePayments();
        $difference = round($countedAmount - $this->getBalances()[$place->value], 2);
        CashMovement::create([
            'kind' => CashMovementKind::Count,
            'place' => $place,
            'amount' => $difference,
            'moved_on' => $countedOn,
            'note' => $note,
            'counted_amount' => $countedAmount,
            'created_by' => $createdBy,
        ]);

        return $difference;
    }

    /**
     * The orders customers paid online, delivered since the first day of the cash box, come in by themselves on InstaPay.
     * One that is no longer delivered or paid online leaves again; one an admin deleted, because it never arrived, stays out.
     */
    public function syncOnlinePayments(): void
    {
        $today = Carbon::today();
        $firstMovementAt = CashMovement::withTrashed()->toBase()->min('created_at');
        $orders = $this->getOnlineOrdersQuery(dateFrom: $firstMovementAt ? Carbon::parse($firstMovementAt)->startOfDay() : $today, dateTo: $today)
            ->selectRaw('id, updated_at, round(' . DeliveryAppStaffService::ORDER_TOTAL_EXPRESSION . ') as total', [OrderSource::EasyOrders->value])
            ->toBase()
            ->get()
            ->keyBy('id');
        $recorded = CashMovement::withTrashed()->whereNotNull('order_id')->get()->keyBy('order_id');

        $recorded->reject(fn (CashMovement $movement): bool => $movement->trashed() || $orders->has($movement->order_id))
            ->each(fn (CashMovement $movement) => $movement->forceDelete());
        $recorded->filter(fn (CashMovement $movement): bool => !$movement->trashed() && $orders->has($movement->order_id) && $movement->amount !== (float)$orders[$movement->order_id]->total)
            ->each(fn (CashMovement $movement) => $movement->update(['amount' => $orders[$movement->order_id]->total]));

        $newOrders = $orders->reject(fn (object $order): bool => $recorded->has($order->id) || (float)$order->total <= 0);
        $deliveredAt = OrderStatusHistory::where('status', 'delivered')->whereIn('order_id', $newOrders->keys())->toBase()->selectRaw('order_id, max(created_at) as delivered_at')->groupBy('order_id')->pluck('delivered_at', 'order_id');
        // Two admins may open the cash box together: the second insert of an order is ignored.
        CashMovement::insertOrIgnore($newOrders->map(fn (object $order): array => [
            'kind' => CashMovementKind::OnlinePayment->value,
            'place' => CashPlace::InstaPay->value,
            'amount' => $order->total,
            'moved_on' => Carbon::parse($deliveredAt[$order->id] ?? $order->updated_at)->toDateString(),
            'order_id' => $order->id,
            'created_at' => now(),
            'updated_at' => now(),
        ])->values()->all());
    }

    /**
     * Both sides of a transfer go together.
     */
    public function delete(int $movementId): void
    {
        $movement = CashMovement::find($movementId);
        if ($movement?->transfer_key) {
            CashMovement::where('transfer_key', $movement->transfer_key)->delete();
            return;
        }
        $movement?->delete();
    }

    /**
     * What each delivery man collected from the orders delivered on [$day] and how much of it he handed over.
     * `previous_remaining` is what he still holds of the days before, counted from the first day of the cash box.
     *
     * @return array<string, mixed>
     */
    public function getHandovers(Carbon $day): array
    {
        $due = $this->getCollectedCash(dateFrom: $day, dateTo: $day);
        $received = $this->getReceivedCash(dateFrom: $day, dateTo: $day);
        $previousRemaining = $this->getPreviousRemaining(day: $day);
        $deliveryMen = DeliveryMan::whereIn('id', $due->keys()->merge($received->keys())->merge($previousRemaining->keys())->unique())->get()->keyBy('id');

        return [
            'delivery_men' => $deliveryMen->map(fn (DeliveryMan $deliveryMan): array => [
                'id' => $deliveryMan->id,
                'name' => $this->getName($deliveryMan),
                'orders_count' => (int)($due->get($deliveryMan->id)?->orders_count ?? 0),
                'due' => (float)($due->get($deliveryMan->id)?->amount ?? 0),
                'received' => (float)($received[$deliveryMan->id] ?? 0),
                'remaining' => round((float)($due->get($deliveryMan->id)?->amount ?? 0) - (float)($received[$deliveryMan->id] ?? 0), 2),
                'previous_remaining' => (float)($previousRemaining[$deliveryMan->id] ?? 0),
            ])->sortByDesc('remaining')->values()->all(),
            'without_delivery_man' => (float)$due->reject(fn ($row, int $deliveryManId): bool => $deliveryMen->has($deliveryManId))->sum('amount'),
            'paid_online' => $this->getPaidOnline(day: $day),
        ];
    }

    /**
     * The day the reminders ask about: it lasts until early morning, so the one at midnight is still about the day that just ended.
     */
    public function getReminderDay(): Carbon
    {
        return Carbon::now(config('order_regions.timezone'))->subHours(self::REMINDER_DAY_ENDS_AT_HOUR)->startOfDay();
    }

    /**
     * The delivery men who still hold cash of [$day], leaving out those the admins do not expect it from that day.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function getUnsettledHandovers(Carbon $day): Collection
    {
        $notExpectedFrom = Cache::get($this->getNotExpectedKey(day: $day), []);

        return collect($this->getHandovers(day: $day)['delivery_men'])
            ->filter(fn (array $deliveryMan): bool => $deliveryMan['remaining'] > 0 && !in_array($deliveryMan['id'], $notExpectedFrom, true))
            ->values();
    }

    /**
     * Stops the reminders about one delivery man for [$day]; what he holds stays on him.
     */
    public function stopReminders(int $deliveryManId, Carbon $day): void
    {
        $key = $this->getNotExpectedKey(day: $day);
        Cache::put($key, array_values(array_unique([...Cache::get($key, []), $deliveryManId])), now()->addDays(2));
    }

    /**
     * The delivery man's row is locked, so the same money is not received twice when two admins press together.
     *
     * @return bool False when it is more than he still holds of that day.
     */
    public function receiveHandover(int $deliveryManId, Carbon $day, float $amount, CashPlace $place, string $receivedOn, ?string $note, ?int $createdBy): bool
    {
        return DB::transaction(function () use ($deliveryManId, $day, $amount, $place, $receivedOn, $note, $createdBy): bool {
            DeliveryMan::whereKey($deliveryManId)->lockForUpdate()->firstOrFail();
            $due = (float)($this->getCollectedCash(dateFrom: $day, dateTo: $day)->get($deliveryManId)?->amount ?? 0);
            $received = (float)($this->getReceivedCash(dateFrom: $day, dateTo: $day)[$deliveryManId] ?? 0);
            if ($amount > round($due - $received, 2)) {
                return false;
            }
            CashMovement::create([
                'kind' => CashMovementKind::Handover,
                'place' => $place,
                'amount' => $amount,
                'moved_on' => $receivedOn,
                'note' => $note,
                'delivery_man_id' => $deliveryManId,
                'collected_for' => $day->toDateString(),
                'created_by' => $createdBy,
            ]);

            return true;
        });
    }

    private function getNotExpectedKey(Carbon $day): string
    {
        return 'cash_not_expected_from:' . $day->toDateString();
    }

    /**
     * Orders are rounded to whole pounds, the way they are paid in cash.
     *
     * @return Collection<int, object{delivery_man_id: int, orders_count: int, amount: float}> Keyed by delivery man; 0 is none.
     */
    private function getCollectedCash(Carbon $dateFrom, Carbon $dateTo): Collection
    {
        return Order::where('order_type', 'default_type')
            ->deliveredBetween(dateFrom: $dateFrom, dateTo: $dateTo)
            ->whereRaw(self::IS_COLLECTED_BY_DELIVERY_MAN)
            ->selectRaw('coalesce(delivery_man_id, 0) as delivery_man_id, count(*) as orders_count, sum(round(' . DeliveryAppStaffService::ORDER_TOTAL_EXPRESSION . ')) as amount', [OrderSource::EasyOrders->value])
            ->groupByRaw('coalesce(delivery_man_id, 0)')
            ->toBase()
            ->get()
            ->keyBy(fn ($row): int => (int)$row->delivery_man_id);
    }

    /**
     * @return Collection<int, float> Keyed by delivery man.
     */
    private function getReceivedCash(Carbon $dateFrom, Carbon $dateTo): Collection
    {
        return CashMovement::handoversFor(dateFrom: $dateFrom, dateTo: $dateTo)
            ->toBase()
            ->selectRaw('delivery_man_id, sum(amount) as total')
            ->groupBy('delivery_man_id')
            ->pluck('total', 'delivery_man_id');
    }

    /**
     * @return Collection<int, float> Keyed by delivery man, only those with something left.
     */
    private function getPreviousRemaining(Carbon $day): Collection
    {
        $firstDay = CashMovement::toBase()->selectRaw('min(coalesce(collected_for, moved_on)) as first_day')->value('first_day');
        $dayBefore = $day->copy()->subDay();
        if (!$firstDay || Carbon::parse($firstDay)->gt($dayBefore)) {
            return collect();
        }
        $received = $this->getReceivedCash(dateFrom: Carbon::parse($firstDay), dateTo: $dayBefore);

        return $this->getCollectedCash(dateFrom: Carbon::parse($firstDay), dateTo: $dayBefore)
            ->except(0)
            ->map(fn ($row, int $deliveryManId): float => round((float)$row->amount - (float)($received[$deliveryManId] ?? 0), 2))
            ->filter(fn (float $remaining): bool => $remaining > 0);
    }

    private function getPaidOnline(Carbon $day): float
    {
        return (float)$this->getOnlineOrdersQuery(dateFrom: $day, dateTo: $day)
            ->selectRaw('sum(round(' . DeliveryAppStaffService::ORDER_TOTAL_EXPRESSION . ')) as amount', [OrderSource::EasyOrders->value])
            ->toBase()
            ->value('amount');
    }

    /**
     * @return Builder<Order>
     */
    private function getOnlineOrdersQuery(Carbon $dateFrom, Carbon $dateTo): Builder
    {
        return Order::where('order_type', 'default_type')
            ->deliveredBetween(dateFrom: $dateFrom, dateTo: $dateTo)
            ->whereRaw('not (' . self::IS_COLLECTED_BY_DELIVERY_MAN . ')');
    }

    /**
     * Names of delivery app accounts.
     *
     * @param array<int, int|null> $ids
     * @return array<int, string>
     */
    public function getNames(array $ids): array
    {
        return DeliveryMan::whereIn('id', array_unique(array_filter($ids)))->get()
            ->mapWithKeys(fn (DeliveryMan $deliveryMan): array => [$deliveryMan->id => $this->getName($deliveryMan)])
            ->all();
    }

    private function getName(DeliveryMan $deliveryMan): string
    {
        return trim($deliveryMan['f_name'] . ' ' . $deliveryMan['l_name']);
    }
}
