@extends('layouts.admin.app')

@section('title', translate('warehouses'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="row g-3">
            <div class="col-lg-4">
                <form action="{{ route('admin.warehouse.warehouses.add') }}" method="post" class="card">
                    @csrf
                    <div class="card-body d-flex flex-column gap-3">
                        <h3 class="mb-0">{{ translate('add_warehouse') }}</h3>
                        <div>
                            <label class="form-label" for="warehouse-name">{{ translate('name') }}</label>
                            <input type="text" name="name" id="warehouse-name" class="form-control" maxlength="100" required
                                   placeholder="{{ translate('for_example_main_warehouse') }}" value="{{ old('name') }}">
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_main" value="1" id="warehouse-is-main">
                            <label class="form-check-label" for="warehouse-is-main">{{ translate('main_warehouse') }}</label>
                        </div>
                        <div class="d-flex justify-content-end">
                            <button type="submit" class="btn btn-primary px-4">{{ translate('add') }}</button>
                        </div>
                    </div>
                </form>
            </div>
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-borderless align-middle mb-0">
                                <thead>
                                <tr>
                                    <th>{{ translate('name') }}</th>
                                    <th class="text-center">{{ translate('products_tracked') }}</th>
                                    <th class="text-center">{{ translate('delivery_accounts') }}</th>
                                    <th>{{ translate('edit') }}</th>
                                </tr>
                                </thead>
                                <tbody>
                                @foreach($warehouses as $warehouse)
                                    <tr>
                                        <td>
                                            <a href="{{ route('admin.warehouse.stock', ['warehouse_id' => $warehouse->id]) }}" class="fw-semibold">{{ $warehouse->name }}</a>
                                            @if($warehouse->is_main)
                                                <span class="badge badge-primary text-bg-primary ms-1">{{ translate('main') }}</span>
                                            @endif
                                        </td>
                                        <td class="text-center">{{ $warehouse->stocks_count }}</td>
                                        <td class="text-center">{{ $warehouse->delivery_men_count }}</td>
                                        <td>
                                            <form action="{{ route('admin.warehouse.warehouses.update', ['id' => $warehouse->id]) }}" method="post" class="d-flex flex-wrap align-items-center gap-2">
                                                @csrf
                                                <input type="text" name="name" class="form-control form-control-sm w-auto" maxlength="100" required
                                                       value="{{ $warehouse->name }}" aria-label="{{ translate('name') }}">
                                                <div class="form-check mb-0">
                                                    <input class="form-check-input" type="checkbox" name="is_main" value="1" id="warehouse-is-main-{{ $warehouse->id }}" {{ $warehouse->is_main ? 'checked' : '' }}>
                                                    <label class="form-check-label" for="warehouse-is-main-{{ $warehouse->id }}">{{ translate('main') }}</label>
                                                </div>
                                                <button type="submit" class="btn btn-sm btn-outline-primary">{{ translate('save') }}</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="fs-12 mt-3 mb-0">{{ translate('orders_take_goods_from_the_branch_of_their_delivery_man_else_from_the_main_warehouse') }}</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
