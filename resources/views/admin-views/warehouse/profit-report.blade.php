@php
    $summary = $report['summary'];
    $orders = $report['orders'];
    $formatMoney = fn (float $amount) => setCurrencySymbol(amount: $amount, currencyCode: getCurrencyCode());
@endphp
@extends('layouts.admin.app')

@section('title', translate('profit_report'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="card mb-3">
            <div class="card-body d-flex justify-content-between align-items-end gap-3 flex-wrap">
                <div>
                    <h3 class="mb-1">{{ translate('profit_report') }}</h3>
                    <p class="mb-0 fs-12 text-body-light">{{ translate('delivered_orders_by_order_date_at_the_fixed_product_costs_shipping_not_included') }}</p>
                </div>
                <form action="{{ route('admin.warehouse.costs.report') }}" method="GET" class="d-flex flex-wrap gap-2 align-items-end">
                    <div>
                        <label class="form-label fs-12 mb-1" for="profit-report-from">{{ translate('from') }}</label>
                        <input type="date" name="from" id="profit-report-from" class="form-control" value="{{ $fromDate->toDateString() }}" max="{{ now()->toDateString() }}">
                    </div>
                    <div>
                        <label class="form-label fs-12 mb-1" for="profit-report-to">{{ translate('to') }}</label>
                        <input type="date" name="to" id="profit-report-to" class="form-control" value="{{ $toDate->toDateString() }}" max="{{ now()->toDateString() }}">
                    </div>
                    <button type="submit" class="btn btn-primary">{{ translate('show') }}</button>
                </form>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-6 col-lg-3">
                <div class="card h-100"><div class="card-body">
                    <div class="fs-12 text-body-light">{{ translate('sales') }} ({{ $summary['orders'] }} {{ translate('orders') }})</div>
                    <div class="h3 mb-0" dir="ltr">{{ $formatMoney($summary['sales']) }}</div>
                </div></div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="card h-100"><div class="card-body">
                    <div class="fs-12 text-body-light">{{ translate('cost_of_goods') }}</div>
                    <div class="h3 mb-0" dir="ltr">{{ $formatMoney($summary['cost']) }}</div>
                </div></div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="card h-100"><div class="card-body">
                    <div class="fs-12 text-body-light">{{ translate('profit') }}</div>
                    <div class="h3 mb-0 {{ $summary['profit'] < 0 ? 'text-danger' : 'text-success' }}" dir="ltr">{{ $formatMoney($summary['profit']) }}</div>
                    @if($summary['margin'] !== null)
                        <div class="fs-12 text-body-light">{{ translate('margin') }}: <span dir="ltr">{{ $summary['margin'] }}%</span></div>
                    @endif
                </div></div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="card h-100"><div class="card-body">
                    <div class="fs-12 text-body-light">{{ translate('losses') }}</div>
                    <div class="h3 mb-0 text-danger" dir="ltr">{{ $formatMoney($summary['waste'] + $summary['lost_returns'] + $summary['count_shortage']) }}</div>
                    <div class="fs-12 text-body-light d-flex flex-column">
                        <span>{{ translate('waste') }}: <span dir="ltr">{{ $formatMoney($summary['waste']) }}</span></span>
                        <span>{{ translate('returns_that_did_not_come_back') }}: <span dir="ltr">{{ $formatMoney($summary['lost_returns']) }}</span></span>
                        <span>{{ translate('missing_in_stock_counts') }}: <span dir="ltr">{{ $formatMoney($summary['count_shortage']) }}</span></span>
                    </div>
                </div></div>
            </div>
        </div>

        @if($summary['orders_missing_cost'] > 0)
            <div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span>{{ $summary['orders_missing_cost'] }} {{ translate('orders_have_products_without_cost_their_profit_is_higher_than_real') }}</span>
                <a class="btn btn-sm btn-outline-dark" href="{{ route('admin.warehouse.costs', ['missing' => 1]) }}">{{ translate('set_the_missing_costs') }}</a>
            </div>
        @endif

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div class="table-responsive">
                    <table class="table table-hover table-borderless align-middle">
                        <thead class="text-capitalize">
                        <tr>
                            <th>{{ translate('order') }}</th>
                            <th class="text-center">{{ translate('sales') }}</th>
                            <th class="text-center d-none d-sm-table-cell">{{ translate('cost_of_goods') }}</th>
                            <th class="text-center">{{ translate('profit') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($orders as $order)
                            <tr>
                                <td>
                                    <a class="fw-semibold" href="{{ route('admin.orders.details', ['id' => $order['id']]) }}">#{{ $order['id'] }}</a>
                                    <div class="fs-12 text-body-light" dir="ltr">{{ $order['created_at']?->format('Y-m-d') }}</div>
                                    @if($order['is_missing_cost'])
                                        <div class="fs-12 text-warning">{{ translate('cost_incomplete') }}</div>
                                    @endif
                                </td>
                                <td class="text-center text-nowrap" dir="ltr">{{ $formatMoney($order['sales']) }}</td>
                                <td class="text-center text-nowrap d-none d-sm-table-cell" dir="ltr">{{ $formatMoney($order['cost']) }}</td>
                                <td class="text-center text-nowrap">
                                    <span class="fw-semibold {{ $order['profit'] < 0 ? 'text-danger' : 'text-success' }}" dir="ltr">{{ $formatMoney($order['profit']) }}</span>
                                    <div class="fs-12 text-body-light d-sm-none">{{ translate('cost_of_goods') }}: <span dir="ltr">{{ $formatMoney($order['cost']) }}</span></div>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="d-flex justify-content-lg-end">
                    {{ $orders->appends(['from' => $fromDate->toDateString(), 'to' => $toDate->toDateString()])->links() }}
                </div>
                @if($orders->isEmpty())
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_delivered_orders_in_this_period'], ['image' => 'default'])
                @endif
            </div>
        </div>
    </div>
@endsection
