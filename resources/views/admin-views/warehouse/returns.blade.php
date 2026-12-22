@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
@endphp
@extends('layouts.admin.app')

@section('title', translate('returns_to_confirm'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div>
                    <h3 class="mb-1">{{ translate('returns_to_confirm') }}</h3>
                    <p class="mb-0 fs-12">{{ translate('these_orders_left_the_warehouse_then_were_canceled_returned_or_postponed_confirm_whether_the_goods_came_back') }}</p>
                    <p class="mb-0 fs-12">{{ translate('if_only_part_came_back_change_the_quantity_the_rest_counts_as_lost') }}</p>
                </div>

                <div class="table-responsive">
                    <table class="table table-borderless align-middle">
                        <thead class="text-capitalize">
                        <tr>
                            <th>{{ translate('order') }}</th>
                            <th>{{ translate('status') }}</th>
                            <th>{{ translate('goods_taken_out') }}</th>
                            <th class="text-center">{{ translate('action') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($pendingReturns as $pendingReturn)
                            @php($dispatch = $pendingReturn['dispatch'])
                            <tr>
                                <td>
                                    <a class="fw-semibold" href="{{ route('admin.orders.details', ['id' => $dispatch->order_id]) }}">#{{ $dispatch->order_id }}</a>
                                    <div class="fs-12 text-body-light">{{ $dispatch->warehouse?->name }}</div>
                                </td>
                                <td>
                                    <span class="badge badge-danger text-bg-danger">{{ translate($dispatch->order?->order_status ?? 'canceled') }}</span>
                                    <div class="fs-12 text-body-light" dir="ltr">{{ $dispatch->updated_at?->format('Y-m-d h:i A') }}</div>
                                </td>
                                <td>
                                    <ul class="list-unstyled mb-0 d-flex flex-column gap-2">
                                        @foreach($pendingReturn['items'] as $item)
                                            @php($itemQuantity = WarehouseStock::formatQuantity($item['quantity']))
                                            <li class="d-flex flex-wrap align-items-center gap-2">
                                                <span class="text-wrap" style="min-width: 8rem">{{ $item['product']?->localized_name ?? translate('deleted_product') }} — <span dir="ltr">{{ $itemQuantity }}</span> {{ WarehouseUnit::ofProduct($item['product'])->label() }}</span>
                                                <label class="d-inline-flex align-items-center gap-1 fs-12 text-body-light mb-0">
                                                    {{ translate('came_back') }}
                                                    <input type="number" form="warehouse-return-{{ $dispatch->id }}" name="returned[{{ $item['product_id'] }}]"
                                                           class="form-control form-control-sm text-center" style="width: 5.5rem"
                                                           min="0" max="{{ $item['quantity'] }}" step="0.001" value="{{ $itemQuantity }}" required>
                                                </label>
                                            </li>
                                        @endforeach
                                    </ul>
                                </td>
                                <td>
                                    <div class="d-flex justify-content-center gap-2 flex-wrap">
                                        <form action="{{ route('admin.warehouse.returns.confirm', ['id' => $dispatch->id]) }}" method="post" id="warehouse-return-{{ $dispatch->id }}">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-success text-nowrap">{{ translate('returned_to_warehouse') }}</button>
                                        </form>
                                        <form action="{{ route('admin.warehouse.returns.not-returned', ['id' => $dispatch->id]) }}" method="post">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap">{{ translate('did_not_come_back') }}</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($pendingReturns->isEmpty())
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_returns_to_confirm'], ['image' => 'default'])
                @endif
            </div>
        </div>
    </div>
@endsection
