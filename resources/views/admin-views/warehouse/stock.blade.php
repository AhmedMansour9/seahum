@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
    use App\Services\WarehouseStockService;
@endphp
@extends('layouts.admin.app')

@section('title', translate('warehouse_stock'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="row g-3 mb-3">
            <div class="col-6 col-lg-3">
                <div class="card h-100"><div class="card-body">
                    <div class="fs-12 text-body-light">{{ translate('products_in_stock') }}</div>
                    <div class="h3 mb-0">{{ $summary['available_products'] }}</div>
                </div></div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="card h-100"><div class="card-body">
                    <div class="fs-12 text-body-light">{{ translate('total_kilograms_in_stock') }}</div>
                    <div class="h3 mb-0">{{ WarehouseStock::formatQuantity($summary['total_kilograms']) }}</div>
                </div></div>
            </div>
            <div class="col-6 col-lg-3">
                <a class="card h-100 text-decoration-none" href="{{ route('admin.warehouse.stock', ['warehouse_id' => $warehouse->id, 'stock_filter' => WarehouseStockService::STOCK_FILTER_LOW]) }}">
                    <div class="card-body">
                        <div class="fs-12 text-body-light">{{ translate('low_stock_products') }}</div>
                        <div class="h3 mb-0 {{ $summary['low_stock_products'] > 0 ? 'text-warning' : '' }}">{{ $summary['low_stock_products'] }}</div>
                    </div>
                </a>
            </div>
            <div class="col-6 col-lg-3">
                <a class="card h-100 text-decoration-none" href="{{ route('admin.warehouse.stock', ['warehouse_id' => $warehouse->id, 'stock_filter' => WarehouseStockService::STOCK_FILTER_NEGATIVE]) }}">
                    <div class="card-body">
                        <div class="fs-12 text-body-light">{{ translate('negative_stock_products') }}</div>
                        <div class="h3 mb-0 {{ $summary['negative_products'] > 0 ? 'text-danger' : '' }}">{{ $summary['negative_products'] }}</div>
                    </div>
                </a>
            </div>
        </div>

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                    <h3 class="mb-0">
                        {{ $warehouse->name }}
                        <span class="badge text-dark bg-body-secondary fw-semibold rounded-50">{{ $stocks->total() }}</span>
                    </h3>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <form action="{{ url()->current() }}" method="GET" class="d-flex flex-wrap gap-2 align-items-center">
                            @if($warehouses->count() > 1)
                                <select name="warehouse_id" class="form-select w-auto" aria-label="{{ translate('warehouse') }}" onchange="this.form.submit()">
                                    @foreach($warehouses as $warehouseOption)
                                        <option value="{{ $warehouseOption->id }}" {{ $warehouseOption->id === $warehouse->id ? 'selected' : '' }}>{{ $warehouseOption->name }}</option>
                                    @endforeach
                                </select>
                            @else
                                <input type="hidden" name="warehouse_id" value="{{ $warehouse->id }}">
                            @endif
                            <select name="stock_filter" class="form-select w-auto" aria-label="{{ translate('stock_status') }}" onchange="this.form.submit()">
                                <option value="">{{ translate('all_products') }}</option>
                                <option value="{{ WarehouseStockService::STOCK_FILTER_AVAILABLE }}" {{ request('stock_filter') === WarehouseStockService::STOCK_FILTER_AVAILABLE ? 'selected' : '' }}>{{ translate('in_stock') }}</option>
                                <option value="{{ WarehouseStockService::STOCK_FILTER_LOW }}" {{ request('stock_filter') === WarehouseStockService::STOCK_FILTER_LOW ? 'selected' : '' }}>{{ translate('low_stock') }}</option>
                                <option value="{{ WarehouseStockService::STOCK_FILTER_NEGATIVE }}" {{ request('stock_filter') === WarehouseStockService::STOCK_FILTER_NEGATIVE ? 'selected' : '' }}>{{ translate('negative_stock') }}</option>
                            </select>
                            <div class="input-group flex-grow-1 max-w-280" style="min-width: 13rem;">
                                <input type="search" name="searchValue" class="form-control"
                                       placeholder="{{ translate('search_by_product_name') }}"
                                       aria-label="{{ translate('search_by_product_name') }}"
                                       value="{{ request('searchValue') }}">
                                <div class="input-group-append search-submit">
                                    <button type="submit" aria-label="{{ translate('search') }}"><i class="fi fi-rr-search"></i></button>
                                </div>
                            </div>
                        </form>
                        <a href="{{ route('admin.warehouse.full-count', ['warehouse_id' => $warehouse->id]) }}" class="btn btn-outline-primary">{{ translate('full_stock_count') }}</a>
                        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#warehouse-stock-in-modal">
                            + {{ translate('add_goods') }}
                        </button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover table-borderless align-middle">
                        <thead class="text-capitalize">
                        <tr>
                            <th>{{ translate('SL') }}</th>
                            <th>{{ translate('product') }}</th>
                            <th class="text-center">{{ translate('quantity') }}</th>
                            <th class="text-center">{{ translate('counted_in') }}</th>
                            <th class="text-center">{{ translate('alert_below') }}</th>
                            <th class="text-center">{{ translate('action') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($stocks as $key => $product)
                            @php
                                $quantity = (float)$product->warehouse_quantity;
                                $lowStockAlert = (float)$product->warehouse_low_stock_alert;
                                $isLowStock = $quantity >= 0 && $lowStockAlert > 0 && $quantity <= $lowStockAlert;
                                $unit = WarehouseUnit::from($product->warehouse_unit);
                            @endphp
                            <tr>
                                <td>{{ $stocks->firstItem() + $key }}</td>
                                <td>
                                    <div class="d-flex gap-2 align-items-center">
                                        <div class="avatar-60 d-flex align-items-center rounded flex-shrink-0">
                                            <img class="img-fluid h-100 object-fit-cover w-100 rounded" alt=""
                                                 src="{{ getStorageImages(path: $product->thumbnail_full_url, type: 'backend-product') }}">
                                        </div>
                                        <div class="overflow-hidden">
                                            <div class="fs-14 max-w-280 text-truncate" title="{{ $product->localized_name }}">{{ $product->localized_name }}</div>
                                            @if(!$product->status)
                                                <div class="fs-12 text-body-light">{{ translate('hidden_on_website') }}</div>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                                <td class="text-center">
                                    <span class="fw-semibold fs-16 {{ $quantity < 0 ? 'text-danger' : ($isLowStock ? 'text-warning' : ($quantity == 0 ? 'text-body-light' : 'text-dark')) }}" dir="ltr">
                                        {{ WarehouseStock::formatQuantity($quantity) }}
                                    </span>
                                    <span class="fs-12 text-body-light">{{ $unit->label() }}</span>
                                    @if($quantity < 0)
                                        <div class="fs-12 text-danger">{{ translate('left_without_stock_in') }}</div>
                                    @elseif($isLowStock)
                                        <div class="fs-12 text-warning">{{ translate('low_stock') }}</div>
                                    @endif
                                </td>
                                <td class="text-center">
                                    <form action="{{ route('admin.warehouse.unit') }}" method="post">
                                        @csrf
                                        <input type="hidden" name="product_id" value="{{ $product->id }}">
                                        <select name="unit" class="form-select form-select-sm w-auto mx-auto" onchange="this.form.submit()" aria-label="{{ translate('counted_in') }}">
                                            @foreach(WarehouseUnit::cases() as $unitOption)
                                                <option value="{{ $unitOption->value }}" {{ $unitOption === $unit ? 'selected' : '' }}>{{ $unitOption->label() }}</option>
                                            @endforeach
                                        </select>
                                    </form>
                                </td>
                                <td class="text-center">
                                    <form action="{{ route('admin.warehouse.low-stock-alert') }}" method="post" class="d-inline-flex gap-1 justify-content-center">
                                        @csrf
                                        <input type="hidden" name="warehouse_id" value="{{ $warehouse->id }}">
                                        <input type="hidden" name="product_id" value="{{ $product->id }}">
                                        <input type="number" name="low_stock_alert" class="form-control form-control-sm text-center" style="width: 5.5rem;"
                                               min="0" step="0.001" required value="{{ WarehouseStock::formatQuantity($lowStockAlert) }}"
                                               aria-label="{{ translate('alert_below') }}">
                                        <button type="submit" class="btn btn-sm btn-outline-primary" title="{{ translate('save') }}" aria-label="{{ translate('save') }}">
                                            <i class="fi fi-rr-check"></i>
                                        </button>
                                    </form>
                                </td>
                                <td>
                                    <div class="d-flex justify-content-center gap-2 flex-nowrap">
                                        <button type="button" class="btn btn-sm btn-outline-success text-nowrap"
                                                data-bs-toggle="modal" data-bs-target="#warehouse-stock-in-modal"
                                                data-product-id="{{ $product->id }}">
                                            + {{ translate('add_goods') }}
                                        </button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap"
                                                data-bs-toggle="modal" data-bs-target="#warehouse-adjust-modal"
                                                data-product-id="{{ $product->id }}" data-product-name="{{ $product->localized_name }}"
                                                data-quantity="{{ WarehouseStock::formatQuantity($quantity) }}" data-unit="{{ $unit->label() }}">
                                            {{ translate('waste_or_count') }}
                                        </button>
                                        @if($warehouses->count() > 1)
                                            <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap"
                                                    data-bs-toggle="modal" data-bs-target="#warehouse-transfer-modal"
                                                    data-product-id="{{ $product->id }}" data-product-name="{{ $product->localized_name }}"
                                                    data-quantity="{{ WarehouseStock::formatQuantity($quantity) }}" data-unit="{{ $unit->label() }}">
                                                {{ translate('transfer') }}
                                            </button>
                                        @endif
                                        <a class="btn btn-sm btn-outline-info icon-btn" title="{{ translate('stock_movements') }}"
                                           href="{{ route('admin.warehouse.movements', ['warehouse_id' => $warehouse->id, 'product_id' => $product->id]) }}">
                                            <i class="fi fi-rr-time-past"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="d-flex justify-content-lg-end">
                    {{ $stocks->links() }}
                </div>
                @if($stocks->isEmpty())
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_product_found'], ['image' => 'default'])
                @endif
            </div>
        </div>
    </div>

    <div class="modal fade" id="warehouse-stock-in-modal" tabindex="-1" aria-labelledby="warehouse-stock-in-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form action="{{ route('admin.warehouse.stock-in') }}" method="post" class="modal-content">
                @csrf
                <input type="hidden" name="warehouse_id" value="{{ $warehouse->id }}">
                <div class="modal-header">
                    <h3 class="modal-title" id="warehouse-stock-in-title">{{ translate('add_goods_to') }} {{ $warehouse->name }}</h3>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ translate('close') }}"></button>
                </div>
                <div class="modal-body d-flex flex-column gap-3">
                    <div>
                        <label class="form-label" for="warehouse-stock-in-product">{{ translate('product') }}</label>
                        <select name="product_id" id="warehouse-stock-in-product" class="form-select" required>
                            <option value="">{{ translate('select_product') }}</option>
                            @foreach($products as $productOption)
                                <option value="{{ $productOption->id }}" data-unit="{{ WarehouseUnit::ofProduct($productOption)->label() }}">{{ $productOption->localized_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="warehouse-stock-in-quantity">{{ translate('quantity') }} (<span data-stock-in-unit>{{ WarehouseUnit::Kilogram->label() }}</span>)</label>
                        <input type="number" name="quantity" id="warehouse-stock-in-quantity" class="form-control" min="0.001" step="0.001" required>
                    </div>
                    <div>
                        <label class="form-label" for="warehouse-stock-in-date">{{ translate('date') }}</label>
                        <input type="date" name="movement_date" id="warehouse-stock-in-date" class="form-control" required
                               value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}">
                    </div>
                    <div>
                        <label class="form-label" for="warehouse-stock-in-note">{{ translate('note') }}</label>
                        <input type="text" name="note" id="warehouse-stock-in-note" class="form-control" maxlength="255"
                               placeholder="{{ translate('for_example_bought_from_the_market') }}">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ translate('cancel') }}</button>
                    <button type="submit" class="btn btn-primary">{{ translate('add_goods') }}</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="warehouse-adjust-modal" tabindex="-1" aria-labelledby="warehouse-adjust-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form action="{{ route('admin.warehouse.adjust') }}" method="post" class="modal-content">
                @csrf
                <input type="hidden" name="warehouse_id" value="{{ $warehouse->id }}">
                <input type="hidden" name="product_id" id="warehouse-adjust-product">
                <div class="modal-header">
                    <h3 class="modal-title" id="warehouse-adjust-title">{{ translate('waste_or_count') }}</h3>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ translate('close') }}"></button>
                </div>
                <div class="modal-body d-flex flex-column gap-3">
                    <div class="p-12 bg-section rounded">
                        <div class="fw-semibold" id="warehouse-adjust-product-name"></div>
                        <div class="fs-12">{{ translate('current_quantity') }}: <span id="warehouse-adjust-current-quantity" dir="ltr"></span> <span data-adjust-unit></span></div>
                    </div>
                    <div class="d-flex flex-wrap gap-3">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="adjustment_type" id="warehouse-adjust-waste" value="waste" checked>
                            <label class="form-check-label" for="warehouse-adjust-waste">{{ translate('record_waste') }}</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="adjustment_type" id="warehouse-adjust-count" value="stock_count">
                            <label class="form-check-label" for="warehouse-adjust-count">{{ translate('stock_count') }}</label>
                        </div>
                    </div>
                    <div>
                        <label class="form-label" for="warehouse-adjust-quantity">{{ translate('quantity') }} (<span data-adjust-unit></span>)</label>
                        <input type="number" name="quantity" id="warehouse-adjust-quantity" class="form-control" min="0" step="0.001" required>
                        <p class="fs-12 mt-2 mb-0">{{ translate('waste_takes_this_quantity_out_count_sets_the_quantity_to_what_you_counted') }}</p>
                    </div>
                    <div>
                        <label class="form-label" for="warehouse-adjust-note">{{ translate('note') }}</label>
                        <input type="text" name="note" id="warehouse-adjust-note" class="form-control" maxlength="255">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ translate('cancel') }}</button>
                    <button type="submit" class="btn btn-primary">{{ translate('save') }}</button>
                </div>
            </form>
        </div>
    </div>
    @if($warehouses->count() > 1)
        <div class="modal fade" id="warehouse-transfer-modal" tabindex="-1" aria-labelledby="warehouse-transfer-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form action="{{ route('admin.warehouse.transfer') }}" method="post" class="modal-content">
                    @csrf
                    <input type="hidden" name="warehouse_id" value="{{ $warehouse->id }}">
                    <input type="hidden" name="product_id" id="warehouse-transfer-product">
                    <div class="modal-header">
                        <h3 class="modal-title" id="warehouse-transfer-title">{{ translate('transfer_from') }} {{ $warehouse->name }}</h3>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ translate('close') }}"></button>
                    </div>
                    <div class="modal-body d-flex flex-column gap-3">
                        <div class="p-12 bg-section rounded">
                            <div class="fw-semibold" id="warehouse-transfer-product-name"></div>
                            <div class="fs-12">{{ translate('current_quantity') }}: <span id="warehouse-transfer-current-quantity" dir="ltr"></span> <span data-transfer-unit></span></div>
                        </div>
                        <div>
                            <label class="form-label" for="warehouse-transfer-to">{{ translate('to_branch') }}</label>
                            <select name="to_warehouse_id" id="warehouse-transfer-to" class="form-select" required>
                                @foreach($warehouses->where('id', '!=', $warehouse->id) as $warehouseOption)
                                    <option value="{{ $warehouseOption->id }}">{{ $warehouseOption->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="form-label" for="warehouse-transfer-quantity">{{ translate('quantity') }} (<span data-transfer-unit></span>)</label>
                            <input type="number" name="quantity" id="warehouse-transfer-quantity" class="form-control" min="0.001" step="0.001" required>
                        </div>
                        <div>
                            <label class="form-label" for="warehouse-transfer-note">{{ translate('note') }}</label>
                            <input type="text" name="note" id="warehouse-transfer-note" class="form-control" maxlength="200">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ translate('cancel') }}</button>
                        <button type="submit" class="btn btn-primary">{{ translate('transfer') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endsection

@push('script')
    <script>
        (function () {
            const stockInModal = document.getElementById('warehouse-stock-in-modal');
            const stockInProduct = stockInModal?.querySelector('#warehouse-stock-in-product');
            const showStockInUnit = function () {
                const unit = stockInProduct.selectedOptions[0]?.dataset.unit ?? '{{ WarehouseUnit::Kilogram->label() }}';
                stockInModal.querySelectorAll('[data-stock-in-unit]').forEach(element => element.textContent = unit);
            };
            stockInProduct?.addEventListener('change', showStockInUnit);
            stockInModal?.addEventListener('show.bs.modal', function (event) {
                const productId = event.relatedTarget?.dataset.productId ?? '';
                stockInModal.querySelector('form').reset();
                stockInProduct.value = productId;
                showStockInUnit();
            });

            const adjustModal = document.getElementById('warehouse-adjust-modal');
            adjustModal?.addEventListener('show.bs.modal', function (event) {
                const trigger = event.relatedTarget;
                adjustModal.querySelector('form').reset();
                adjustModal.querySelector('#warehouse-adjust-product').value = trigger?.dataset.productId ?? '';
                adjustModal.querySelector('#warehouse-adjust-product-name').textContent = trigger?.dataset.productName ?? '';
                adjustModal.querySelector('#warehouse-adjust-current-quantity').textContent = trigger?.dataset.quantity ?? '0';
                adjustModal.querySelectorAll('[data-adjust-unit]').forEach(element => element.textContent = trigger?.dataset.unit ?? '');
            });

            const transferModal = document.getElementById('warehouse-transfer-modal');
            transferModal?.addEventListener('show.bs.modal', function (event) {
                const trigger = event.relatedTarget;
                transferModal.querySelector('form').reset();
                transferModal.querySelector('#warehouse-transfer-product').value = trigger?.dataset.productId ?? '';
                transferModal.querySelector('#warehouse-transfer-product-name').textContent = trigger?.dataset.productName ?? '';
                transferModal.querySelector('#warehouse-transfer-current-quantity').textContent = trigger?.dataset.quantity ?? '0';
                transferModal.querySelectorAll('[data-transfer-unit]').forEach(element => element.textContent = trigger?.dataset.unit ?? '');
            });
        })();
    </script>
    @if(session('saved_count_warehouse_id'))
        <script>
            'use strict';
            localStorage.removeItem('warehouse-count-{{ auth('admin')->id() }}-{{ session('saved_count_warehouse_id') }}');
        </script>
    @endif
@endpush
