@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
@endphp
@extends('layouts.admin.app')

@section('title', translate('delivery_men_custody'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div>
                    <h3 class="mb-1">{{ translate('delivery_men_custody') }}</h3>
                    <p class="mb-0 fs-12 text-body-light">{{ translate('what_each_delivery_man_has_now_orders_out_for_delivery_and_goods_he_must_bring_back') }}</p>
                </div>

                @if($custodies->isEmpty())
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_goods_with_delivery_men_now'], ['image' => 'default'])
                @else
                    <div class="row g-3">
                        @foreach($custodies as $custody)
                            <div class="col-12 col-xl-6">
                                <div class="border rounded p-3 h-100 d-flex flex-column gap-3">
                                    <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
                                        <div>
                                            <div class="fw-semibold fs-16">
                                                {{ $custody['delivery_man'] ? trim($custody['delivery_man']->f_name . ' ' . $custody['delivery_man']->l_name) : translate('without_delivery_man_shipping_company') }}
                                            </div>
                                            <div class="fs-12 text-body-light">{{ $custody['warehouse']?->name }}</div>
                                        </div>
                                        <div class="d-flex gap-2 flex-wrap">
                                            <span class="badge badge-info text-bg-info">{{ $custody['out_orders']->count() }} {{ translate('out_for_delivery') }}</span>
                                            @if($custody['return_orders']->isNotEmpty())
                                                <span class="badge badge-danger text-bg-danger">{{ $custody['return_orders']->count() }} {{ translate('to_bring_back') }}</span>
                                            @endif
                                        </div>
                                    </div>

                                    <div class="table-responsive">
                                        <table class="table table-sm table-borderless align-middle mb-0">
                                            <thead>
                                            <tr>
                                                <th>{{ translate('product') }}</th>
                                                <th class="text-center">{{ translate('out_for_delivery') }}</th>
                                                <th class="text-center">{{ translate('to_bring_back') }}</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @foreach($custody['items'] as $item)
                                                @php($unitLabel = WarehouseUnit::ofProduct($item['product'])->label())
                                                <tr>
                                                    <td class="text-wrap" style="min-width: 8rem">{{ $item['product']?->localized_name ?? translate('deleted_product') . ' #' . $item['product_id'] }}</td>
                                                    <td class="text-center text-nowrap">
                                                        @if($item['out'] > 0)
                                                            <span dir="ltr">{{ WarehouseStock::formatQuantity($item['out']) }}</span> <span class="fs-12 text-body-light">{{ $unitLabel }}</span>
                                                        @else
                                                            <span class="text-body-light">—</span>
                                                        @endif
                                                    </td>
                                                    <td class="text-center text-nowrap">
                                                        @if($item['to_return'] > 0)
                                                            <span class="fw-semibold text-danger" dir="ltr">{{ WarehouseStock::formatQuantity($item['to_return']) }}</span> <span class="fs-12 text-body-light">{{ $unitLabel }}</span>
                                                        @else
                                                            <span class="text-body-light">—</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>

                                    <div class="d-flex flex-column gap-2 fs-12">
                                        @if($custody['out_orders']->isNotEmpty())
                                            <div class="d-flex flex-wrap gap-1 align-items-center">
                                                <span class="text-body-light">{{ translate('out_for_delivery') }}:</span>
                                                @foreach($custody['out_orders'] as $orderId)
                                                    <a class="badge text-dark bg-body-secondary text-decoration-none" href="{{ route('admin.orders.details', ['id' => $orderId]) }}">#{{ $orderId }}</a>
                                                @endforeach
                                            </div>
                                        @endif
                                        @if($custody['return_orders']->isNotEmpty())
                                            <div class="d-flex flex-wrap gap-1 align-items-center">
                                                <span class="text-body-light">{{ translate('to_bring_back') }}:</span>
                                                @foreach($custody['return_orders'] as $orderId)
                                                    <a class="badge badge-danger text-bg-danger text-decoration-none" href="{{ route('admin.orders.details', ['id' => $orderId]) }}">#{{ $orderId }}</a>
                                                @endforeach
                                                <a class="ms-auto" href="{{ route('admin.warehouse.returns') }}">{{ translate('confirm_returns') }}</a>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
