@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
@endphp
@extends('layouts.admin.app')

@section('title', translate('confirmed_orders_shortages'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                    <div>
                        <h3 class="mb-1">{{ translate('what_confirmed_orders_need_from_the_market') }}</h3>
                        <p class="mb-0 fs-12">{{ translate('confirmed_and_processing_orders_compared_with') }} {{ $warehouse->name }}</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        @if($warehouses->count() > 1)
                            <form action="{{ route('admin.warehouse.shortages') }}" method="GET">
                                @if($showAll)
                                    <input type="hidden" name="show_all" value="1">
                                @endif
                                <select name="warehouse_id" class="form-select form-select-sm w-auto" aria-label="{{ translate('branch') }}" onchange="this.form.submit()">
                                    @foreach($warehouses as $warehouseOption)
                                        <option value="{{ $warehouseOption->id }}" {{ $warehouseOption->id === $warehouse->id ? 'selected' : '' }}>{{ $warehouseOption->name }}</option>
                                    @endforeach
                                </select>
                            </form>
                        @endif
                        <span class="badge badge-danger text-bg-danger fs-12 px-3 py-2">
                            {{ $shortageCount }} {{ translate('products_short') }}
                        </span>
                        <a class="btn btn-sm {{ $showAll ? 'btn-outline-primary' : 'btn-primary' }}" href="{{ route('admin.warehouse.shortages', ['warehouse_id' => $warehouse->id]) }}">{{ translate('shortages_only') }}</a>
                        <a class="btn btn-sm {{ $showAll ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.warehouse.shortages', ['warehouse_id' => $warehouse->id, 'show_all' => 1]) }}">{{ translate('all_ordered_products') }}</a>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover table-borderless align-middle">
                        <thead class="text-capitalize">
                        <tr>
                            <th>{{ translate('product') }}</th>
                            <th class="text-center">{{ translate('ordered') }}</th>
                            <th class="text-center">{{ translate('in_warehouse') }}</th>
                            <th class="text-center">{{ translate('buy_from_market') }}</th>
                            <th>{{ translate('orders') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($items as $item)
                            @php($unitLabel = WarehouseUnit::ofProduct($item['product'])->label())
                            <tr>
                                <td>
                                    <div class="d-flex gap-2 align-items-center">
                                        <div class="avatar-60 d-flex align-items-center rounded flex-shrink-0">
                                            <img class="img-fluid h-100 object-fit-cover w-100 rounded" alt=""
                                                 src="{{ getStorageImages(path: $item['product']?->thumbnail_full_url, type: 'backend-product') }}">
                                        </div>
                                        <div class="fs-14 max-w-280 text-truncate" title="{{ $item['product']?->localized_name }}">
                                            {{ $item['product']?->localized_name ?? translate('deleted_product') . ' #' . $item['product_id'] }}
                                        </div>
                                    </div>
                                </td>
                                <td class="text-center"><span class="fw-semibold" dir="ltr">{{ WarehouseStock::formatQuantity($item['needed']) }}</span> <span class="fs-12 text-body-light">{{ $unitLabel }}</span></td>
                                <td class="text-center"><span class="{{ $item['in_stock'] < 0 ? 'text-danger' : '' }}" dir="ltr">{{ WarehouseStock::formatQuantity($item['in_stock']) }}</span> <span class="fs-12 text-body-light">{{ $unitLabel }}</span></td>
                                <td class="text-center">
                                    @if($item['shortage'] > 0)
                                        <span class="badge badge-danger text-bg-danger fs-14"><span dir="ltr">{{ WarehouseStock::formatQuantity($item['shortage']) }}</span> {{ $unitLabel }}</span>
                                    @else
                                        <span class="badge badge-success text-bg-success">{{ translate('available') }}</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="d-flex flex-wrap gap-1">
                                        @foreach($item['order_ids'] as $orderId)
                                            <a class="badge text-dark bg-body-secondary text-decoration-none" href="{{ route('admin.orders.details', ['id' => $orderId]) }}">#{{ $orderId }}</a>
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($items->isEmpty())
                    @include('layouts.admin.partials._empty-state', ['text' => $showAll ? 'no_confirmed_orders' : 'nothing_to_buy_from_the_market'], ['image' => 'default'])
                @endif
            </div>
        </div>
    </div>
@endsection
