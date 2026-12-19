<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\WarehouseEasyOrdersLink;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * EasyOrders order lines keep only the EasyOrders product name (and variant), never a store product.
 * Staff link each such item once to a store product or offer, so the warehouse counts it like a website order.
 */
class WarehouseEasyOrdersLinkService
{
    /**
     * Orders in these statuses have not left the warehouse yet, so an unlinked item in them still needs a link.
     */
    public const OPEN_ORDER_STATUSES = ['pending', 'confirmed', 'processing'];

    public function makeItemKey(string $itemName, ?string $itemVariant): string
    {
        return sha1(mb_strtolower(trim($itemName)) . '|' . mb_strtolower(trim((string)$itemVariant)));
    }

    /**
     * Store product lines stay as they are, EasyOrders lines become their linked product; unlinked ones are left out.
     *
     * @param Collection<int, OrderDetail> $orderLines Loaded with order_id, product_id, qty, product_details and variant.
     * @return Collection<int, array{order_id: int, product_id: int, qty: float}>
     */
    public function toProductLines(Collection $orderLines): Collection
    {
        $itemKeys = $orderLines->whereNull('product_id')->map(fn (OrderDetail $line) => $this->getLineItemKey(line: $line))->filter()->unique()->values();
        $links = $itemKeys->isEmpty() ? collect() : WarehouseEasyOrdersLink::whereIn('item_key', $itemKeys)->get()->keyBy('item_key');

        return $orderLines
            ->map(function (OrderDetail $line) use ($links) {
                if ($line->product_id) {
                    return ['order_id' => $line->order_id, 'product_id' => $line->product_id, 'qty' => (float)$line->qty];
                }
                $link = $links->get($this->getLineItemKey(line: $line));
                return $link ? ['order_id' => $line->order_id, 'product_id' => $link->product_id, 'qty' => round($line->qty * $link->quantity, 3)] : null;
            })
            ->filter()
            ->values();
    }

    /**
     * Every EasyOrders item ever ordered, items without a link first, then the most recently ordered.
     */
    public function getItemList(?string $searchValue, bool $onlyUnlinked, int|string|null $dataLimit): LengthAwarePaginator
    {
        $items = OrderDetail::without('storage')->whereNull('product_id')
            ->selectRaw('product_details, variant, COUNT(DISTINCT order_id) as orders_count, MAX(created_at) as last_ordered_at')
            ->groupBy('product_details', 'variant')
            ->get()
            ->map(fn (OrderDetail $line) => [
                'name' => $this->getLineItemName(line: $line),
                'variant' => $line->variant ?: null,
                'orders_count' => (int)$line->orders_count,
                'last_ordered_at' => $line->last_ordered_at,
            ])
            ->filter(fn (array $item) => $item['name'] !== null)
            ->groupBy(fn (array $item) => $this->makeItemKey(itemName: $item['name'], itemVariant: $item['variant']))
            ->map(fn (Collection $groups, string $itemKey) => [
                'key' => $itemKey,
                'name' => trim($groups->first()['name']),
                'variant' => $groups->first()['variant'],
                'orders_count' => $groups->sum('orders_count'),
                'last_ordered_at' => $groups->max('last_ordered_at') ? Carbon::parse($groups->max('last_ordered_at')) : null,
            ]);

        $links = WarehouseEasyOrdersLink::with(['product' => fn ($query) => $query->select(['products.id', 'products.name'])->withLocalizedName(), 'product.warehouseUnit'])
            ->get()
            ->keyBy('item_key');

        $items = $items
            ->map(fn (array $item) => [...$item, 'link' => $links->get($item['key'])])
            ->when($searchValue, fn (Collection $items) => $items->filter(fn (array $item) => mb_stripos($item['name'] . ' ' . $item['variant'], trim($searchValue)) !== false))
            ->when($onlyUnlinked, fn (Collection $items) => $items->whereNull('link'))
            ->sortBy([
                fn (array $first, array $second) => ($first['link'] !== null) <=> ($second['link'] !== null),
                fn (array $first, array $second) => $second['last_ordered_at'] <=> $first['last_ordered_at'],
            ])
            ->values();

        $dataLimit = (int)$dataLimit ?: 15;
        $page = Paginator::resolveCurrentPage();
        return (new Paginator($items->forPage($page, $dataLimit)->values(), $items->count(), $dataLimit, $page, ['path' => Paginator::resolveCurrentPath()]))
            ->appends(['searchValue' => $searchValue, 'unlinked' => $onlyUnlinked ? 1 : null]);
    }

    /**
     * EasyOrders items without a link inside orders that have not left the warehouse yet.
     */
    public function countUnlinkedInOpenOrders(): int
    {
        $itemKeys = OrderDetail::without('storage')->whereNull('product_id')
            ->whereIn('order_id', Order::whereIn('order_status', self::OPEN_ORDER_STATUSES)->select('id'))
            ->get(['product_details', 'variant'])
            ->map(fn (OrderDetail $line) => $this->getLineItemKey(line: $line))
            ->filter()
            ->unique();

        return $itemKeys->isEmpty() ? 0 : $itemKeys->diff(WarehouseEasyOrdersLink::whereIn('item_key', $itemKeys)->pluck('item_key'))->count();
    }

    public function link(string $itemName, ?string $itemVariant, int $productId, float $quantity): void
    {
        WarehouseEasyOrdersLink::updateOrCreate(
            ['item_key' => $this->makeItemKey(itemName: $itemName, itemVariant: $itemVariant)],
            ['item_name' => trim($itemName), 'item_variant' => $itemVariant ? trim($itemVariant) : null, 'product_id' => $productId, 'quantity' => $quantity],
        );
    }

    public function unlink(string $itemName, ?string $itemVariant): void
    {
        WarehouseEasyOrdersLink::where('item_key', $this->makeItemKey(itemName: $itemName, itemVariant: $itemVariant))->delete();
    }

    /**
     * Store products and offers an EasyOrders item can be linked to.
     *
     * @return Collection<int, Product>
     */
    public function getProductOptions(): Collection
    {
        return Product::withoutGlobalScopes()
            ->where('product_type', 'physical')
            ->shownInWarehouse()
            ->with('warehouseUnit')
            ->select(['products.id', 'products.name'])
            ->withLocalizedName()
            ->orderByRaw('COALESCE(localized_name, products.name)')
            ->get();
    }

    private function getLineItemKey(OrderDetail $line): ?string
    {
        $itemName = $this->getLineItemName(line: $line);
        return $itemName === null ? null : $this->makeItemKey(itemName: $itemName, itemVariant: $line->variant);
    }

    private function getLineItemName(OrderDetail $line): ?string
    {
        $productDetails = json_decode((string)$line->product_details, true);
        $itemName = trim((string)($productDetails['name'] ?? ''));

        return is_array($productDetails) && ($productDetails['source'] ?? null) === OrderSource::EasyOrders->value && $itemName !== '' ? $itemName : null;
    }
}
