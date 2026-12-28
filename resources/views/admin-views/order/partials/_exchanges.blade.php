@php
    use App\Enums\Warehouse\WarehouseDispatchStatus;
@endphp
@foreach($orderExchanges as $exchange)
    @php($isExchangeOrder = $exchange->exchange_order_id === (int)$order['id'])
    <div class="bg-warning bg-opacity-10 fs-12 px-12 py-10 text-dark rounded d-flex flex-column gap-1">
        <div class="fw-semibold">
            {{ $isExchangeOrder ? translate('exchange_of_order') : translate('exchanged_with_order') }}
            <a class="text-primary text-underline" href="{{ route('admin.orders.details', ['id' => $isExchangeOrder ? $exchange->order_id : $exchange->exchange_order_id]) }}">#{{ $isExchangeOrder ? $exchange->order_id : $exchange->exchange_order_id }}</a>
            @if(!$isExchangeOrder && $exchange->exchangeOrder)
                <span class="text-muted fw-normal">({{ translate($exchange->exchangeOrder->order_status) }})</span>
            @endif
        </div>
        <div class="text-break">
            {{ translate('the_customer_gives_back') }}:
            {{ $exchange->items->map(fn ($item) => $item->quantity . ' × ' . $item->name . ($item->variant ? ' (' . $item->variant . ')' : ''))->implode('، ') }}
        </div>
        @if($exchange->refund_amount > 0)
            <div class="fw-semibold">{{ translate('give_back_to_the_customer') }}: {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $exchange->refund_amount), currencyCode: getCurrencyCode()) }}</div>
        @endif
        <div class="text-muted">
            {{ match ($exchange->return_status) {
                WarehouseDispatchStatus::Returned => translate('returned_to_warehouse'),
                WarehouseDispatchStatus::NotReturned => translate('did_not_come_back'),
                default => translate('waiting_for_the_items_to_reach_the_warehouse'),
            } }}
        </div>
    </div>
@endforeach
