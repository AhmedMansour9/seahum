@php
    $shippingAddress = json_decode(json_encode($order['shipping_address_data']), true) ?: [];
    $customerName = $shippingAddress['contact_person_name'] ?? trim(($order->customer?->f_name ?? '') . ' ' . ($order->customer?->l_name ?? ''));
    $customerPhone = $shippingAddress['phone'] ?? $order->customer?->phone;
    $orderNumber = $order->order_source === \App\Enums\OrderSource::EasyOrders ? $order->external_order_id : $order['id'];
@endphp
<div class="receipt">
    <div class="center">
        <div class="title">{{ $companyName }}</div>
        @if($companyPhone)
            <div class="muted" dir="ltr">{{ $companyPhone }}</div>
        @endif
    </div>
    <div class="divider"></div>

    <div class="row"><span class="big">{{ translate('receipt_order') }} #{{ $orderNumber }}</span><span class="muted">{{ $order['created_at']->format('d/m/Y h:i A') }}</span></div>
    @if($order->order_source === \App\Enums\OrderSource::EasyOrders)
        <div class="muted">{{ translate('EasyOrders') }}</div>
    @endif
    <div class="divider"></div>

    <div class="block">
        <div class="big">{{ $customerName }}</div>
        @if($customerPhone)
            <div dir="ltr" style="text-align: start">{{ $customerPhone }}</div>
        @endif
        @if(!empty($shippingAddress['city']))
            <div>{{ $shippingAddress['city'] }}</div>
        @endif
        @if(!empty($shippingAddress['address']))
            <div>{{ getShippingAddressLine($shippingAddress) }}</div>
        @endif
    </div>
    <div class="divider"></div>

    @foreach($order->details as $detail)
        <div class="item">
            <div class="item-name">{{ $detail->getInvoiceProductName() }}</div>
            @if($detail['variant'])
                <div class="muted">{{ $detail['variant'] }}</div>
            @endif
            <div class="row"><span>{{ $detail['qty'] }} × {{ $formatPrice($detail['price']) }}</span><span>{{ $formatPrice($detail['price'] * $detail['qty']) }}</span></div>
        </div>
    @endforeach
    @foreach($order->luckyWheelGifts as $luckyWheelGift)
        <div class="item">
            <div class="item-name">{{ $luckyWheelGift->getLocalizedName() }}</div>
            <div class="row"><span>{{ translate('lucky_wheel_gifts') }}</span><span>{{ translate('free_gift') }}</span></div>
        </div>
    @endforeach
    <div class="divider"></div>

    <div class="row"><span>{{ translate('receipt_subtotal') }}</span><span>{{ $formatPrice($priceSummary['itemPrice'] - $priceSummary['itemDiscount']) }}</span></div>
    @if($priceSummary['extraDiscount'] > 0 || $priceSummary['couponDiscount'] > 0)
        <div class="row"><span>{{ translate('receipt_discount') }}</span><span>- {{ $formatPrice($priceSummary['extraDiscount'] + $priceSummary['couponDiscount']) }}</span></div>
    @endif
    <div class="row"><span>{{ translate('receipt_shipping') }}</span><span>{{ $formatPrice($priceSummary['shippingTotal']) }}</span></div>
    <div class="divider"></div>
    <div class="row total"><span>{{ translate('receipt_total') }}</span><span>{{ $formatPrice($priceSummary['totalAmount']) }}</span></div>
    <div class="row muted"><span>{{ translate('receipt_payment') }}</span><span>{{ translate($order['payment_method']) }} - {{ translate($order['payment_status']) }}</span></div>

    @if($order['order_note'])
        <div class="divider"></div>
        <div class="block"><b>{{ translate('receipt_note') }}:</b> {{ $order['order_note'] }}</div>
    @endif

    <div class="divider"></div>
    <div class="app-download">
        <img src="{{ dynamicAsset(path: 'public/assets/back-end/img/seahum-app-qr.svg') }}" alt="">
        <div class="center">
            <div class="big">{{ translate('receipt_download_app') }}</div>
            <div class="muted">{{ translate('receipt_scan_code') }}</div>
            <div class="app-systems"><span>{{ translate('receipt_android') }}</span><span>{{ translate('receipt_iphone') }}</span></div>
        </div>
    </div>
    @if($appPromotion['is_delivery_free'])
        <div class="app-offer center">
            <div class="app-offer-title">{{ translate('receipt_free_delivery') }}</div>
            <div class="big">{{ translate('receipt_free_delivery_when_ordering_from_app') }}</div>
            <div class="muted">{{ translate('receipt_free_delivery_terms') }}</div>
        </div>
    @endif
    @if($appPromotion['category_names'])
        <div class="center app-categories">
            <div class="big">{{ translate('receipt_what_we_have') }}</div>
            <div>
                @foreach($appPromotion['category_names'] as $categoryName)
                    <span>{{ $categoryName }}</span>
                @endforeach
            </div>
        </div>
    @endif
</div>
