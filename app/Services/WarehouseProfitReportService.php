<?php

namespace App\Services;

use App\Enums\Warehouse\WarehouseDispatchStatus;
use App\Enums\Warehouse\WarehouseMovementType;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderExchange;
use App\Models\WarehouseOrderDispatch;
use App\Models\WarehouseProductCost;
use App\Models\WarehouseStockMovement;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Profit of delivered orders and the value of goods lost, both at the fixed product costs.
 * Sales are the goods only: line prices less line, coupon and extra discounts; shipping is left out.
 */
class WarehouseProfitReportService
{
    /**
     * @return array{summary: array{orders: int, sales: float, cost: float, profit: float, margin: float|null, orders_missing_cost: int, waste: float, lost_returns: float, count_shortage: float}, orders: LengthAwarePaginator}
     */
    public function getReport(Carbon $fromDate, Carbon $toDate, int $page = 1, int $perPage = 15): array
    {
        $unitCosts = $this->getUnitCosts();
        $orders = $this->getOrderProfits(
            orders: Order::where('order_status', 'delivered')->whereBetween('created_at', [$fromDate->copy()->startOfDay(), $toDate->copy()->endOfDay()]),
            unitCosts: $unitCosts,
        );
        $sales = round($orders->sum('sales'), 2);
        $cost = round($orders->sum('cost'), 2);

        return [
            'summary' => [
                'orders' => $orders->count(),
                'sales' => $sales,
                'cost' => $cost,
                'profit' => round($sales - $cost, 2),
                'margin' => $sales > 0 ? round(($sales - $cost) / $sales * 100, 1) : null,
                'orders_missing_cost' => $orders->where('is_missing_cost', true)->count(),
                ...$this->getLosses(fromDate: $fromDate, toDate: $toDate, unitCosts: $unitCosts),
            ],
            'orders' => new LengthAwarePaginator(
                items: $orders->forPage($page, $perPage)->values(),
                total: $orders->count(),
                perPage: $perPage,
                currentPage: $page,
                options: ['path' => LengthAwarePaginator::resolveCurrentPath()],
            ),
        ];
    }

    /**
     * Totals of the orders delivered in the period, whenever they were placed, with the delivery fees customers paid.
     *
     * @return array{orders: int, sales: float, shipping: float, cost: float, orders_missing_cost: int, sales_missing_cost: float, waste: float, lost_returns: float, count_shortage: float}
     */
    public function getDeliveredTotals(Carbon $fromDate, Carbon $toDate): array
    {
        $unitCosts = $this->getUnitCosts();
        $orders = $this->getOrderProfits(orders: Order::deliveredBetween(dateFrom: $fromDate, dateTo: $toDate), unitCosts: $unitCosts);
        $ordersMissingCost = $orders->where('is_missing_cost', true);

        return [
            'orders' => $orders->count(),
            'sales' => round($orders->sum('sales'), 2),
            'shipping' => round($orders->sum('shipping'), 2),
            'cost' => round($orders->sum('cost'), 2),
            'orders_missing_cost' => $ordersMissingCost->count(),
            'sales_missing_cost' => round($ordersMissingCost->sum('sales'), 2),
            ...$this->getLosses(fromDate: $fromDate, toDate: $toDate, unitCosts: $unitCosts),
        ];
    }

    /**
     * @return Collection<int, float>
     */
    private function getUnitCosts(): Collection
    {
        return WarehouseProductCost::pluck('unit_cost', 'product_id')->map(fn ($unitCost) => (float)$unitCost);
    }

    /**
     * @param Collection<int, float> $unitCosts
     * @return array{waste: float, lost_returns: float, count_shortage: float}
     */
    private function getLosses(Carbon $fromDate, Carbon $toDate, Collection $unitCosts): array
    {
        return [
            'waste' => $this->getMovementsValue(type: WarehouseMovementType::Waste, fromDate: $fromDate, toDate: $toDate, unitCosts: $unitCosts),
            'lost_returns' => $this->getLostReturnsValue(fromDate: $fromDate, toDate: $toDate, unitCosts: $unitCosts),
            'count_shortage' => $this->getMovementsValue(type: WarehouseMovementType::StockCount, fromDate: $fromDate, toDate: $toDate, unitCosts: $unitCosts),
        ];
    }

    /**
     * @param Builder<Order> $orders
     * @param Collection<int, float> $unitCosts
     * @return Collection<int, array{id: int, created_at: Carbon, sales: float, shipping: float, cost: float, profit: float, is_missing_cost: bool}>
     */
    private function getOrderProfits(Builder $orders, Collection $unitCosts): Collection
    {
        $orders = $orders->orderByDesc('id')->get(['id', 'created_at', 'discount_amount', 'extra_discount', 'shipping_cost']);
        $orderIds = $orders->pluck('id');
        $lineTotals = OrderDetail::without('storage')
            ->whereIn('order_id', $orderIds)
            ->selectRaw('order_id, SUM(price * qty - discount) as goods_total')
            ->groupBy('order_id')
            ->pluck('goods_total', 'order_id');
        $netQuantitiesOut = WarehouseStockMovement::whereIn('order_id', $orderIds)
            ->whereIn('type', [WarehouseMovementType::OrderOut, WarehouseMovementType::OrderReturn])
            ->get(['order_id', 'product_id', 'quantity'])
            ->groupBy('order_id');

        $exchangeCredits = OrderExchange::whereIn('exchange_order_id', $orderIds)->pluck('credit_amount', 'exchange_order_id');

        return $orders->map(function (Order $order) use ($lineTotals, $netQuantitiesOut, $unitCosts, $exchangeCredits) {
            $goodsTotal = (float)($lineTotals[$order->id] ?? 0);
            $creditBeyondGoods = max((float)($exchangeCredits[$order->id] ?? 0) - $goodsTotal, 0);
            $sales = round($goodsTotal - (float)$order->discount_amount - (float)$order->extra_discount - $creditBeyondGoods, 2);
            $cost = 0.0;
            $isMissingCost = false;
            foreach ($netQuantitiesOut->get($order->id, collect())->groupBy('product_id') as $productId => $movements) {
                $quantityOut = -(float)$movements->sum('quantity');
                if ($quantityOut <= 0) {
                    continue;
                }
                if (!$unitCosts->has($productId)) {
                    $isMissingCost = true;
                    continue;
                }
                $cost += $quantityOut * $unitCosts[$productId];
            }
            $cost = round($cost, 2);

            return [
                'id' => $order->id,
                'created_at' => $order->created_at,
                'sales' => $sales,
                'shipping' => (float)$order->shipping_cost,
                'cost' => $cost,
                'profit' => round($sales - $cost, 2),
                'is_missing_cost' => $isMissingCost || !$netQuantitiesOut->has($order->id),
            ];
        });
    }

    /**
     * Value of what a movement type took out in the period (waste, or what counts found missing).
     *
     * @param Collection<int, float> $unitCosts
     */
    private function getMovementsValue(WarehouseMovementType $type, Carbon $fromDate, Carbon $toDate, Collection $unitCosts): float
    {
        return round(WarehouseStockMovement::where('type', $type)
            ->where('quantity', '<', 0)
            ->whereDate('movement_date', '>=', $fromDate->toDateString())
            ->whereDate('movement_date', '<=', $toDate->toDateString())
            ->get(['product_id', 'quantity'])
            ->sum(fn (WarehouseStockMovement $movement) => -(float)$movement->quantity * ($unitCosts[$movement->product_id] ?? 0)), 2);
    }

    /**
     * Value of goods of canceled or returned orders that never came back, for returns settled in the period.
     *
     * @param Collection<int, float> $unitCosts
     */
    private function getLostReturnsValue(Carbon $fromDate, Carbon $toDate, Collection $unitCosts): float
    {
        $settledDispatches = WarehouseOrderDispatch::whereIn('status', [WarehouseDispatchStatus::Returned, WarehouseDispatchStatus::NotReturned])
            ->whereBetween('resolved_at', [$fromDate->copy()->startOfDay(), $toDate->copy()->endOfDay()])
            ->get(['order_id', 'warehouse_id']);
        if ($settledDispatches->isEmpty()) {
            return 0.0;
        }

        return round(WarehouseStockMovement::whereIn('order_id', $settledDispatches->pluck('order_id'))
            ->whereIn('type', [WarehouseMovementType::OrderOut, WarehouseMovementType::OrderReturn])
            ->get(['order_id', 'warehouse_id', 'product_id', 'quantity'])
            ->filter(fn (WarehouseStockMovement $movement) => $settledDispatches->contains(fn ($dispatch) => $dispatch->order_id === $movement->order_id && $dispatch->warehouse_id === $movement->warehouse_id))
            ->groupBy(fn (WarehouseStockMovement $movement) => $movement->order_id . '-' . $movement->product_id)
            ->sum(function (Collection $movements) use ($unitCosts) {
                $quantityLost = -(float)$movements->sum('quantity');
                return $quantityLost > 0 ? $quantityLost * ($unitCosts[$movements->first()->product_id] ?? 0) : 0;
            }), 2);
    }
}
