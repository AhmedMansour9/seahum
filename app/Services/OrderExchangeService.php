<?php

namespace App\Services;

use App\Enums\Warehouse\WarehouseDispatchStatus;
use App\Enums\Warehouse\WarehouseMovementType;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderExchange;
use App\Models\OrderExchangeItem;
use App\Models\Product;
use App\Models\WarehouseOrderDispatch;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Exchanges items of a delivered order for other products: the products go out in a new order that asks the customer
 * for the difference only, and the items given back wait in the warehouse returns until staff confirm them.
 */
class OrderExchangeService
{
    public function __construct(
        private readonly DeliveryAppStaffOrderCreateService $orderCreateService,
        private readonly WarehouseOrderService              $warehouseOrderService,
        private readonly WarehouseStockService              $warehouseStockService,
    )
    {
    }

    public function isExchangeable(Order $order): bool
    {
        return $order['order_status'] === 'delivered' && $order['order_type'] === 'default_type' && $order['seller_is'] === 'admin';
    }

    /**
     * What the customer still has of each line, with the price they paid for one piece.
     *
     * @return Collection<int, array{id: int, name: string, variant: string|null, quantity: int, unit_price: float}>
     */
    public function getExchangeableLines(Order $order): Collection
    {
        $exchangedQuantities = OrderExchangeItem::whereHas('exchange', fn ($query) => $query->where('order_id', $order['id'])->inEffect())
            ->get(['order_detail_id', 'quantity'])
            ->groupBy('order_detail_id')
            ->map(fn (Collection $items) => $items->sum('quantity'));

        return OrderDetail::without('storage')->where('order_id', $order['id'])->orderBy('id')->get()
            ->map(fn (OrderDetail $line) => [
                'id' => (int)$line['id'],
                'name' => (string)(json_decode((string)$line['product_details'], true)['name'] ?? translate('item')),
                'variant' => $line['variant'] ?: null,
                'quantity' => (int)$line['qty'] - (int)$exchangedQuantities->get($line['id'], 0),
                'unit_price' => $line['qty'] > 0 ? round(max($line['price'] - $line['discount'] / $line['qty'], 0), 2) : 0.0,
            ])
            ->filter(fn (array $line) => $line['quantity'] > 0)
            ->values();
    }

    /**
     * Exchanges this order started or came from.
     *
     * @return Collection<int, OrderExchange>
     */
    public function getOrderExchanges(int $orderId): Collection
    {
        return OrderExchange::with(['items', 'exchangeOrder:id,order_status'])
            ->where('order_id', $orderId)
            ->orWhere('exchange_order_id', $orderId)
            ->orderBy('id')
            ->get();
    }

    /**
     * What the delivery app needs to exchange an order's items and to show the exchanges it is part of.
     *
     * @return array{exchangeable_items: Collection<int, array{id: int, quantity: int, unit_price: float}>, exchanges: Collection<int, array<string, mixed>>}
     */
    public function getAppOrderExchangeData(Order $order): array
    {
        return [
            'exchangeable_items' => $this->isExchangeable(order: $order)
                ? $this->getExchangeableLines(order: $order)->map(fn (array $line) => Arr::only($line, ['id', 'quantity', 'unit_price']))
                : collect(),
            'exchanges' => $this->getOrderExchanges(orderId: (int)$order['id'])->map(fn (OrderExchange $exchange) => [
                'order_id' => $exchange->order_id,
                'exchange_order_id' => $exchange->exchange_order_id,
                'exchange_order_status' => $exchange->exchangeOrder?->order_status,
                'refund_amount' => $exchange->refund_amount,
                'return_status' => $exchange->return_status->value,
                'items' => $exchange->items->map(fn (OrderExchangeItem $item) => $item->only(['name', 'variant', 'quantity'])),
            ]),
        ];
    }

    /**
     * @param array{returned: array<int, int>, products: array<int, array{id: int, variant: string|null, quantity: int, price: float}>, credit: float, shipping_cost: float, note: string|null} $data Returned: order detail id => quantity.
     * @return array{status: bool, message: string, order_id?: int}
     */
    public function createExchange(int $orderId, array $data, DeliveryMan $staff): array
    {
        $staffLocale = getDefaultLanguage();

        return DB::transaction(function () use ($orderId, $data, $staff, $staffLocale): array {
            $order = Order::lockForUpdate()->find($orderId);
            if (!$order || !$this->isExchangeable(order: $order)) {
                return ['status' => false, 'message' => translate('only_delivered_orders_can_be_exchanged')];
            }

            $lines = $this->getExchangeableLines(order: $order)->keyBy('id');
            $returnedQuantities = collect($data['returned']);
            if ($returnedQuantities->isEmpty()) {
                return ['status' => false, 'message' => translate('choose_what_the_customer_gives_back')];
            }
            if ($returnedQuantities->contains(fn (int $quantity, int $lineId) => $quantity > ($lines[$lineId]['quantity'] ?? 0))) {
                return ['status' => false, 'message' => translate('the_customer_cannot_give_back_more_than_they_have')];
            }
            $returnedValue = $returnedQuantities->map(fn (int $quantity, int $lineId) => $quantity * $lines[$lineId]['unit_price'])->sum();
            if (round($data['credit'] - $returnedValue, 2) > 0) {
                return ['status' => false, 'message' => translate('the_credit_cannot_be_more_than_what_the_customer_paid_for_these_items')];
            }

            $amounts = self::getAmounts(
                goodsAmount: collect($data['products'])->sum(fn (array $product) => $product['price'] * $product['quantity']),
                credit: $data['credit'],
                shippingCost: $data['shipping_cost'],
            );
            $returnedItems = $returnedQuantities->map(fn (int $quantity, int $lineId) => [...$lines[$lineId], 'quantity' => $quantity]);
            $shippingAddress = json_decode(json_encode($order['shipping_address_data']), true) ?: [];

            $result = $this->orderCreateService->createInHouseOrder(
                data: [
                    'contact_person_name' => $shippingAddress['contact_person_name'] ?? '',
                    'phone' => $shippingAddress['phone'] ?? '',
                    'order_note' => $this->getOrderNote(order: $order, returnedItems: $returnedItems, refundAmount: $amounts['refund'], note: $data['note']),
                    'shipping_cost' => $amounts['shipping_cost'],
                    'discount' => $amounts['discount'],
                    'products' => $data['products'],
                ],
                actorId: $staff['id'],
                actorType: 'delivery_man',
                orderAttributes: [
                    'order_status' => 'confirmed',
                    'customer_id' => $order['customer_id'],
                    'is_guest' => $order['is_guest'],
                    'shipping_address' => $order['shipping_address'],
                    'shipping_address_data' => $shippingAddress,
                    'governorate' => $order['governorate'],
                    'area' => $order['area'],
                ],
            );
            if (!$result['status']) {
                return $result;
            }

            $exchange = OrderExchange::create([
                'order_id' => $order['id'],
                'exchange_order_id' => $result['order_id'],
                'credit_amount' => $data['credit'],
                'refund_amount' => $amounts['refund'],
                'return_status' => WarehouseDispatchStatus::ReturnPending,
                'warehouse_quantities' => $this->getWarehouseQuantities(returnedQuantities: $returnedQuantities),
                'created_by' => $staff['id'],
            ]);
            $exchange->items()->createMany($returnedItems->map(fn (array $item) => [
                'order_detail_id' => $item['id'],
                'name' => mb_substr($item['name'], 0, 255),
                'variant' => $item['variant'],
                'quantity' => $item['quantity'],
            ])->values()->all());

            return ['status' => true, 'message' => __(key: 'new-messages.exchange_order_created', locale: $staffLocale), 'order_id' => $result['order_id']];
        });
    }

    /**
     * The credit pays for the new products first, then for the delivery; what is left goes back to the customer.
     *
     * @return array{discount: float, shipping_cost: float, refund: float}
     */
    public static function getAmounts(float $goodsAmount, float $credit, float $shippingCost): array
    {
        $discount = min($credit, $goodsAmount);
        $creditLeft = $credit - $discount;

        return [
            'discount' => round($discount, 2),
            'shipping_cost' => round(max($shippingCost - $creditLeft, 0), 2),
            'refund' => round(max($creditLeft - $shippingCost, 0), 2),
        ];
    }

    /**
     * @return Collection<int, array{exchange: OrderExchange, items: Collection<int, array{product_id: int, product: ?Product, quantity: float}>}>
     */
    public function getPendingReturns(): Collection
    {
        $exchanges = OrderExchange::awaitingReturn()->with(['items', 'exchangeOrder:id,order_status'])->orderBy('id')->get();
        $products = $this->warehouseOrderService->getProducts(productIds: $exchanges->flatMap(fn (OrderExchange $exchange) => array_keys($exchange->warehouse_quantities))->unique()->all());

        return $exchanges->map(fn (OrderExchange $exchange) => [
            'exchange' => $exchange,
            'items' => collect($this->getReturnableQuantities(exchange: $exchange))
                ->map(fn (float $quantity, int $productId) => ['product_id' => $productId, 'product' => $products->get($productId), 'quantity' => $quantity])
                ->values(),
        ]);
    }

    /**
     * @param array<int, float>|null $returnedQuantities Product id => quantity that came back; null when everything came back.
     */
    public function confirmReturn(int $exchangeId, ?int $adminId, ?array $returnedQuantities = null): bool
    {
        return DB::transaction(function () use ($exchangeId, $adminId, $returnedQuantities) {
            $exchange = OrderExchange::lockForUpdate()->findOrFail($exchangeId);
            if ($exchange->return_status !== WarehouseDispatchStatus::ReturnPending) {
                return false;
            }
            $warehouseId = WarehouseOrderDispatch::where('order_id', $exchange->order_id)->lockForUpdate()->value('warehouse_id')
                ?? $this->warehouseStockService->getMainWarehouse()?->id;

            $confirmedQuantities = [];
            foreach ($warehouseId ? $this->getReturnableQuantities(exchange: $exchange) : [] as $productId => $quantity) {
                $returnedQuantity = $returnedQuantities === null ? $quantity : round(min(max((float)($returnedQuantities[$productId] ?? 0), 0), $quantity), 3);
                if ($returnedQuantity <= 0) {
                    continue;
                }
                $this->warehouseStockService->applyMovement(
                    warehouseId: $warehouseId,
                    productId: $productId,
                    type: WarehouseMovementType::OrderReturn,
                    quantityChange: $returnedQuantity,
                    orderId: $exchange->order_id,
                    adminId: $adminId,
                    note: translate('exchanged_with_order') . ' #' . $exchange->exchange_order_id,
                );
                $confirmedQuantities[$productId] = $returnedQuantity;
            }

            $exchange->update([
                'return_status' => WarehouseDispatchStatus::Returned,
                'returned_quantities' => $confirmedQuantities,
                'resolved_by' => $adminId,
                'resolved_at' => now(),
            ]);
            return true;
        });
    }

    public function markNotReturned(int $exchangeId, ?int $adminId): bool
    {
        return (bool)OrderExchange::where(['id' => $exchangeId, 'return_status' => WarehouseDispatchStatus::ReturnPending])
            ->update(['return_status' => WarehouseDispatchStatus::NotReturned, 'resolved_by' => $adminId, 'resolved_at' => now()]);
    }

    /**
     * Never more than the order still has out; orders that took nothing out (older than the warehouse) put back all they give back.
     *
     * @return array<int, float>
     */
    private function getReturnableQuantities(OrderExchange $exchange): array
    {
        $quantitiesOut = $this->warehouseOrderService->getQuantitiesOutByProduct(orderId: $exchange->order_id);

        return collect($exchange->warehouse_quantities)
            ->map(fn ($quantity, $productId) => (float)min($quantity, $quantitiesOut[$productId] ?? $quantity))
            ->filter(fn (float $quantity) => $quantity > 0)
            ->all();
    }

    /**
     * @param Collection<int, int> $returnedQuantities Order detail id => quantity.
     * @return array<int, float>
     */
    private function getWarehouseQuantities(Collection $returnedQuantities): array
    {
        $returnedLines = OrderDetail::without('storage')->whereIn('id', $returnedQuantities->keys())
            ->get(['id', 'order_id', 'product_id', 'qty', 'product_details', 'variant'])
            ->each(fn (OrderDetail $line) => $line->qty = $returnedQuantities[$line->id]);

        return $this->warehouseOrderService->getLineQuantities(orderLines: $returnedLines);
    }

    /**
     * What the delivery man reads on the new order, always in the language of the invoices whatever the staff member's app uses.
     *
     * @param Collection<int, array{name: string, variant: string|null, quantity: int}> $returnedItems
     */
    private function getOrderNote(Order $order, Collection $returnedItems, float $refundAmount, ?string $note): string
    {
        $noteLocale = config('app.invoice_product_name_locale');
        $translateNote = fn (string $key): string => __(key: 'new-messages.' . $key, locale: $noteLocale);
        $items = $returnedItems->map(fn (array $item) => $item['quantity'] . ' × ' . $item['name'] . ($item['variant'] ? ' (' . $item['variant'] . ')' : ''))->implode('، ');

        return collect([
            $translateNote('exchange_of_order') . ' #' . $order['id'],
            $translateNote('take_from_the_customer') . ': ' . $items,
            $refundAmount > 0 ? $translateNote('give_back_to_the_customer') . ': ' . $refundAmount : null,
            $note,
        ])->filter()->implode("\n");
    }
}
