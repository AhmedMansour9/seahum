@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
@endphp
@extends('layouts.admin.app')

@section('title', translate('product_costs'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="row g-3 mb-3">
            <div class="col-sm-6">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="fs-12 text-body-light">{{ translate('stock_value_at_cost') }}</div>
                        <div class="h3 mb-0" dir="ltr">{{ setCurrencySymbol(amount: $summary['stock_value'], currencyCode: getCurrencyCode()) }}</div>
                    </div>
                </div>
            </div>
            <div class="col-sm-6">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="fs-12 text-body-light">{{ translate('products_in_stock_without_cost') }}</div>
                        <div class="h3 mb-0 {{ $summary['products_without_cost'] > 0 ? 'text-danger' : '' }}">{{ $summary['products_without_cost'] }}</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                    <div>
                        <h3 class="mb-1">{{ translate('product_costs') }}</h3>
                        <p class="mb-0 fs-12">{{ translate('the_cost_of_one_kilogram_or_piece_of_each_product') }}</p>
                    </div>
                    <form action="{{ url()->current() }}" method="GET" class="d-flex flex-wrap gap-2 align-items-center">
                        @if(request()->boolean('missing'))
                            <input type="hidden" name="missing" value="1">
                        @endif
                        <div class="input-group flex-grow-1" style="min-width: 13rem;">
                            <input type="search" name="searchValue" class="form-control" value="{{ request('searchValue') }}"
                                   placeholder="{{ translate('search_by_product_name') }}" aria-label="{{ translate('search') }}">
                            <button type="submit" class="btn btn-primary">{{ translate('search') }}</button>
                        </div>
                    </form>
                </div>

                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <a class="btn btn-sm {{ request()->boolean('missing') ? 'btn-outline-primary' : 'btn-primary' }}" href="{{ route('admin.warehouse.costs') }}">{{ translate('all_products') }}</a>
                    <a class="btn btn-sm {{ request()->boolean('missing') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.warehouse.costs', ['missing' => 1]) }}">{{ translate('without_cost') }}</a>
                </div>

                @if($products->count() > 0)
                    <div class="table-responsive">
                        <table class="table table-borderless align-middle">
                            <thead class="text-capitalize">
                            <tr>
                                <th>{{ translate('product') }}</th>
                                <th class="text-center d-none d-sm-table-cell">{{ translate('in_warehouse') }}</th>
                                <th>{{ translate('cost_per_unit') }}</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($products as $product)
                                @php($unitLabel = WarehouseUnit::ofProduct($product)->label())
                                <tr>
                                    <td class="text-wrap" style="min-width: 7.5rem">
                                        <div class="fw-semibold">{{ $product->localized_name }}</div>
                                        @if($product->warehouse_cost_updated_at)
                                            <div class="fs-12 text-body-light">{{ translate('updated') }}: <span dir="ltr">{{ \Illuminate\Support\Carbon::parse($product->warehouse_cost_updated_at)->format('Y-m-d') }}</span></div>
                                        @endif
                                        <div class="fs-12 text-body-light d-sm-none">{{ translate('in_warehouse') }}: <span dir="ltr">{{ WarehouseStock::formatQuantity($product->warehouse_quantity) }}</span> {{ $unitLabel }}</div>
                                    </td>
                                    <td class="text-center text-nowrap d-none d-sm-table-cell">
                                        <span class="{{ $product->warehouse_quantity < 0 ? 'text-danger' : '' }}" dir="ltr">{{ WarehouseStock::formatQuantity($product->warehouse_quantity) }}</span>
                                        <span class="fs-12 text-body-light">{{ $unitLabel }}</span>
                                    </td>
                                    <td>
                                        <form action="{{ route('admin.warehouse.costs.update', ['productId' => $product->id]) }}" method="post" class="d-flex flex-wrap gap-2 align-items-center" style="min-width: 8rem">
                                            @csrf
                                            <input type="number" name="unit_cost" class="form-control" min="0" step="0.01" style="width: 6.5rem"
                                                   value="{{ $product->warehouse_unit_cost !== null ? (float)$product->warehouse_unit_cost : '' }}"
                                                   placeholder="—" aria-label="{{ translate('cost_per_unit') }}: {{ $product->localized_name }}">
                                            <span class="fs-12 text-body-light text-nowrap">{{ getCurrencySymbol(currencyCode: getCurrencyCode()) }} / {{ $unitLabel }}</span>
                                            <button type="submit" class="btn btn-sm btn-outline-primary">{{ translate('save') }}</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex justify-content-end">{!! $products->links() !!}</div>
                @else
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_product_found'], ['image' => 'default'])
                @endif
            </div>
        </div>
    </div>
@endsection
