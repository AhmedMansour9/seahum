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
                        @foreach($pendingExchangeReturns as $pendingReturn)
                            @php($exchange = $pendingReturn['exchange'])
                            <tr>
                                <td>
                                    <a class="fw-semibold" href="{{ route('admin.orders.details', ['id' => $exchange->order_id]) }}">#{{ $exchange->order_id }}</a>
                                    <div class="fs-12 text-body-light">
                                        {{ translate('exchanged_with_order') }}
                                        <a href="{{ route('admin.orders.details', ['id' => $exchange->exchange_order_id]) }}">#{{ $exchange->exchange_order_id }}</a>
                                    </div>
                                </td>
                                <td>
                                    <span class="badge badge-warning text-bg-warning">{{ translate('exchange') }}</span>
                                    <div class="fs-12 text-body-light">{{ translate('the_new_order') }}: {{ translate($exchange->exchangeOrder->order_status) }}</div>
                                    <div class="fs-12 text-body-light" dir="ltr">{{ $exchange->created_at?->format('Y-m-d h:i A') }}</div>
                                </td>
                                <td>
                                    <div class="fs-12 text-body-light text-wrap mb-2">{{ $exchange->items->map(fn ($item) => $item->quantity . ' × ' . $item->name)->implode('، ') }}</div>
                                    @include('admin-views.warehouse.partials._return-items', ['items' => $pendingReturn['items'], 'formId' => 'warehouse-exchange-return-' . $exchange->id])
                                </td>
                                <td>
                                    <div class="d-flex justify-content-center gap-2 flex-wrap">
                                        <form action="{{ route('admin.warehouse.exchange-returns.confirm', ['id' => $exchange->id]) }}" method="post" id="warehouse-exchange-return-{{ $exchange->id }}">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-success text-nowrap">{{ translate('returned_to_warehouse') }}</button>
                                        </form>
                                        <form action="{{ route('admin.warehouse.exchange-returns.not-returned', ['id' => $exchange->id]) }}" method="post">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap">{{ translate('did_not_come_back') }}</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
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
                                    @include('admin-views.warehouse.partials._return-items', ['items' => $pendingReturn['items'], 'formId' => 'warehouse-return-' . $dispatch->id])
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
                @if($pendingReturns->isEmpty() && $pendingExchangeReturns->isEmpty())
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_returns_to_confirm'], ['image' => 'default'])
                @endif
            </div>
        </div>
    </div>
@endsection
