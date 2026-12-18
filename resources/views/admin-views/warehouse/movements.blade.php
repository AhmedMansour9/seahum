@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
    use App\Services\WarehouseProductCostService;
    use App\Utils\Helpers;

    $canSeeCosts = Helpers::module_permission_check(WarehouseProductCostService::MODULE_PERMISSION);
@endphp
@extends('layouts.admin.app')

@section('title', translate('stock_movements'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                    <h3 class="mb-0">
                        {{ translate('stock_movements') }}
                        <span class="badge text-dark bg-body-secondary fw-semibold rounded-50">{{ $movements->total() }}</span>
                    </h3>
                    <form action="{{ url()->current() }}" method="GET" class="d-flex flex-wrap gap-2">
                        @if($warehouses->count() > 1)
                            <select name="warehouse_id" class="form-select w-auto" aria-label="{{ translate('warehouse') }}">
                                <option value="">{{ translate('all_warehouses') }}</option>
                                @foreach($warehouses as $warehouseOption)
                                    <option value="{{ $warehouseOption->id }}" {{ (string)$filters['warehouse_id'] === (string)$warehouseOption->id ? 'selected' : '' }}>{{ $warehouseOption->name }}</option>
                                @endforeach
                            </select>
                        @endif
                        <select name="product_id" class="form-select w-auto max-w-280" aria-label="{{ translate('product') }}">
                            <option value="">{{ translate('all_products') }}</option>
                            @foreach($products as $productOption)
                                <option value="{{ $productOption->id }}" {{ (string)$filters['product_id'] === (string)$productOption->id ? 'selected' : '' }}>{{ $productOption->localized_name }}</option>
                            @endforeach
                        </select>
                        <select name="type" class="form-select w-auto" aria-label="{{ translate('type') }}">
                            <option value="">{{ translate('all_types') }}</option>
                            @foreach($movementTypes as $movementType)
                                <option value="{{ $movementType->value }}" {{ $filters['type'] === $movementType->value ? 'selected' : '' }}>{{ $movementType->label() }}</option>
                            @endforeach
                        </select>
                        <input type="number" name="order_id" class="form-control w-auto" style="max-width: 8rem;" min="1"
                               placeholder="{{ translate('order_id') }}" aria-label="{{ translate('order_id') }}" value="{{ $filters['order_id'] }}">
                        <button type="submit" class="btn btn-primary">{{ translate('filter') }}</button>
                    </form>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover table-borderless align-middle">
                        <thead class="text-capitalize">
                        <tr>
                            <th>{{ translate('date') }}</th>
                            <th>{{ translate('product') }}</th>
                            <th>{{ translate('type') }}</th>
                            <th class="text-center">{{ translate('quantity') }}</th>
                            <th class="text-center">{{ translate('balance_after') }}</th>
                            <th>{{ translate('details') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($movements as $movement)
                            <tr>
                                <td class="text-nowrap">
                                    <div dir="ltr">{{ $movement->movement_date?->format('Y-m-d') }}</div>
                                    <div class="fs-12 text-body-light" dir="ltr">{{ $movement->created_at?->format('h:i A') }}</div>
                                </td>
                                <td>
                                    <div class="max-w-200 text-truncate" title="{{ $movement->product?->localized_name }}">{{ $movement->product?->localized_name ?? translate('deleted_product') }}</div>
                                    @if($warehouses->count() > 1)
                                        <div class="fs-12 text-body-light">{{ $movement->warehouse?->name }}</div>
                                    @endif
                                </td>
                                <td>
                                    <span class="badge badge-{{ $movement->type->badgeTone() }} text-bg-{{ $movement->type->badgeTone() }}">{{ $movement->type->label() }}</span>
                                </td>
                                <td class="text-center fw-semibold {{ $movement->quantity < 0 ? 'text-danger' : 'text-success' }}">
                                    <span dir="ltr">{{ $movement->quantity > 0 ? '+' : '' }}{{ WarehouseStock::formatQuantity($movement->quantity) }}</span>
                                    <span class="fs-12 fw-normal text-body-light">{{ WarehouseUnit::ofProduct($movement->product)->label() }}</span>
                                </td>
                                <td class="text-center"><span class="{{ $movement->balance_after < 0 ? 'text-danger' : '' }}" dir="ltr">{{ WarehouseStock::formatQuantity($movement->balance_after) }}</span></td>
                                <td class="fs-12">
                                    @if($movement->order_id)
                                        <a href="{{ route('admin.orders.details', ['id' => $movement->order_id]) }}">{{ translate('order') }} #{{ $movement->order_id }}</a>
                                    @endif
                                    @if($movement->unit_cost !== null && $canSeeCosts)
                                        <div>{{ translate('cost_per') }} {{ WarehouseUnit::ofProduct($movement->product)->label() }}: {{ setCurrencySymbol(amount: $movement->unit_cost, currencyCode: getCurrencyCode()) }}</div>
                                    @endif
                                    @if($movement->note)
                                        <div class="max-w-200 text-truncate" title="{{ $movement->note }}">{{ $movement->note }}</div>
                                    @endif
                                    <div class="text-body-light">{{ $movement->admin?->name ?? translate('automatic') }}</div>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="d-flex justify-content-lg-end">
                    {{ $movements->links() }}
                </div>
                @if($movements->isEmpty())
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_stock_movements_yet'], ['image' => 'default'])
                @endif
            </div>
        </div>
    </div>
@endsection
