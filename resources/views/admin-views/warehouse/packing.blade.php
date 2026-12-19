@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
@endphp
@extends('layouts.admin.app')

@section('title', translate('order_packing_list'))

@push('css_or_js')
    <style>
        @media print {
            body * { visibility: hidden; }
            #warehouse-packing-list, #warehouse-packing-list * { visibility: visible; }
            #warehouse-packing-list { position: absolute; inset-inline-start: 0; top: 0; width: 100%; }
            .warehouse-packing-order { break-inside: avoid; }
        }
    </style>
@endpush

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                    <div>
                        <h3 class="mb-1">
                            {{ translate('order_packing_list') }}
                            <span class="badge text-dark bg-body-secondary fw-semibold rounded-50">{{ $packingOrders->count() }}</span>
                        </h3>
                        <p class="mb-0 fs-12 text-body-light">{{ translate('confirmed_orders_not_out_yet_offers_are_shown_as_their_components') }}</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        @if($warehouses->count() > 1)
                            <select class="form-select w-auto" aria-label="{{ translate('branch') }}" onchange="window.location.href = this.value">
                                @foreach($warehouses as $warehouseOption)
                                    <option value="{{ route('admin.warehouse.packing', ['warehouse_id' => $warehouseOption->id]) }}" {{ $warehouseOption->id === $warehouse->id ? 'selected' : '' }}>{{ $warehouseOption->name }}</option>
                                @endforeach
                            </select>
                        @endif
                        <a class="btn btn-outline-primary" href="{{ route('admin.warehouse.shortages', ['warehouse_id' => $warehouse->id, 'show_all' => 1]) }}">{{ translate('totals_per_product') }}</a>
                        @if($packingOrders->isNotEmpty())
                            <button type="button" class="btn btn-primary" onclick="window.print()">
                                <i class="fi fi-rr-print"></i> {{ translate('print') }}
                            </button>
                        @endif
                    </div>
                </div>

                @if($packingOrders->isEmpty())
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_confirmed_orders_to_pack'], ['image' => 'default'])
                @else
                    <div id="warehouse-packing-list">
                        <h4 class="d-none d-print-block mb-3">{{ translate('order_packing_list') }} — {{ $warehouse->name }} — {{ now()->format('Y-m-d h:i A') }}</h4>
                        <div class="row g-3">
                            @foreach($packingOrders as $packingOrder)
                                @php($order = $packingOrder['order'])
                                <div class="col-12 col-md-6 col-xl-4 warehouse-packing-order">
                                    <div class="border rounded p-3 h-100 d-flex flex-column gap-2">
                                        <div class="d-flex justify-content-between align-items-start gap-2">
                                            <div>
                                                <a class="fw-semibold fs-16" href="{{ route('admin.orders.details', ['id' => $order->id]) }}">#{{ $order->id }}</a>
                                                <div class="fs-12 text-body-light" dir="ltr">{{ $order->created_at?->format('Y-m-d h:i A') }}</div>
                                            </div>
                                            <span class="badge text-dark bg-body-secondary text-wrap text-start">
                                                {{ $order->deliveryMan ? trim($order->deliveryMan->f_name . ' ' . $order->deliveryMan->l_name) : translate('no_delivery_man_yet') }}
                                            </span>
                                        </div>
                                        @if($packingOrder['items']->isEmpty())
                                            <div class="fs-12 text-warning">{{ translate('nothing_to_pack_check_the_easy_orders_links') }}</div>
                                        @else
                                            <ul class="list-unstyled mb-0 d-flex flex-column gap-1">
                                                @foreach($packingOrder['items'] as $item)
                                                    <li class="d-flex justify-content-between gap-2 border-bottom pb-1">
                                                        <span class="text-wrap">
                                                            <span class="d-inline-block border rounded me-1 align-middle d-print-inline-block" style="width: 0.9rem; height: 0.9rem"></span>
                                                            {{ $item['product']?->localized_name ?? translate('deleted_product') . ' #' . $item['product_id'] }}
                                                        </span>
                                                        <span class="fw-semibold text-nowrap"><span dir="ltr">{{ WarehouseStock::formatQuantity($item['quantity']) }}</span> {{ WarehouseUnit::ofProduct($item['product'])->label() }}</span>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
