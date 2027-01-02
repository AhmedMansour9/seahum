@php
    $direction = \Illuminate\Support\Facades\Session::get('direction') ?? 'ltr';
    $formatPrice = fn ($amount) => setCurrencySymbol(amount: usdToDefaultCurrency(amount: $amount), currencyCode: getCurrencyCode());
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ $direction }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ translate('receipt') }} {{ collect($receipts)->map(fn ($receipt) => '#' . $receipt['order']['id'])->implode(' ') }}</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { width: 72mm; margin: 0 auto; padding: 4mm 0; font-family: Tahoma, Arial, sans-serif; font-size: 12px; line-height: 1.5; color: #000; background: #fff; }
        .center { text-align: center; }
        .title { font-size: 16px; font-weight: 700; }
        .big { font-size: 15px; font-weight: 700; }
        .muted { font-size: 11px; }
        .divider { border-top: 1px dashed #000; margin: 6px 0; }
        .row { display: flex; justify-content: space-between; gap: 8px; }
        .row > span:last-child { text-align: end; white-space: nowrap; }
        .block { word-break: break-word; overflow-wrap: anywhere; }
        .item { margin-bottom: 5px; }
        .item-name { font-weight: 700; word-break: break-word; overflow-wrap: anywhere; }
        .total { font-size: 16px; font-weight: 700; }
        .app-download { display: flex; align-items: center; gap: 1mm; break-inside: avoid; }
        .app-download svg { flex: none; width: 32mm; height: 32mm; }
        .app-download > div { flex: 1; }
        .app-systems { display: flex; justify-content: center; gap: 6px; margin-top: 6px; }
        .app-systems span { border: 1.5px solid #000; border-radius: 4px; padding: 1px 7px; font-size: 13px; font-weight: 700; }
        .app-offer { margin-top: 6px; padding: 5px 4px; border: 3px double #000; border-radius: 8px; break-inside: avoid; }
        .app-offer-title { font-size: 22px; font-weight: 700; line-height: 1.3; }
        .app-categories { margin-top: 8px; break-inside: avoid; }
        .app-categories > div:last-child { display: flex; flex-wrap: wrap; justify-content: center; gap: 4px; margin-top: 4px; }
        .app-categories span { border: 1px solid #000; border-radius: 10px; padding: 0 7px; font-weight: 700; }
        .no-print { text-align: center; margin: 8px 0; }
        .receipt + .receipt { break-before: page; padding-top: 4mm; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body>
    @foreach($receipts as $receipt)
        @include('admin-views.order.partials._receipt', ['order' => $receipt['order'], 'priceSummary' => $receipt['priceSummary']])
    @endforeach

    @if($printsOnOpen ?? true)
    <div class="no-print"><button type="button" onclick="window.print()">{{ translate('receipt_print') }}</button></div>
    <script>window.addEventListener('load', function () { window.print(); });</script>
    @endif
</body>
</html>
