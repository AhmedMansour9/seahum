@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
@endphp
@extends('layouts.admin.app')

@section('title', translate('easy_orders_products'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                    <div>
                        <h3 class="mb-1">{{ translate('easy_orders_products') }}</h3>
                        <p class="mb-0 fs-12">{{ translate('link_each_easy_orders_product_to_what_it_takes_out_of_the_warehouse') }}</p>
                    </div>
                    <form action="{{ url()->current() }}" method="GET" class="d-flex flex-wrap gap-2 align-items-center">
                        @if(request()->boolean('unlinked'))
                            <input type="hidden" name="unlinked" value="1">
                        @endif
                        <div class="input-group flex-grow-1" style="min-width: 13rem;">
                            <input type="search" name="searchValue" class="form-control" value="{{ request('searchValue') }}"
                                   placeholder="{{ translate('search_by_product_name') }}" aria-label="{{ translate('search') }}">
                            <button type="submit" class="btn btn-primary">{{ translate('search') }}</button>
                        </div>
                    </form>
                </div>

                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <a class="btn btn-sm {{ request()->boolean('unlinked') ? 'btn-outline-primary' : 'btn-primary' }}" href="{{ route('admin.warehouse.easy-orders-links') }}">{{ translate('all_products') }}</a>
                    <a class="btn btn-sm {{ request()->boolean('unlinked') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.warehouse.easy-orders-links', ['unlinked' => 1]) }}">
                        {{ translate('not_linked_yet') }}
                    </a>
                    @if($unlinkedInOpenOrdersCount > 0)
                        <span class="fs-12 text-danger">{{ $unlinkedInOpenOrdersCount }} {{ translate('products_without_a_link_in_open_orders') }}</span>
                    @endif
                </div>

                @if($items->count() > 0)
                    <div class="table-responsive">
                        <table class="table table-borderless align-middle">
                            <thead class="text-capitalize">
                            <tr>
                                <th>{{ translate('easy_orders_product') }}</th>
                                <th class="text-center">{{ translate('orders') }}</th>
                                <th>{{ translate('takes_out_of_the_warehouse_per_piece') }}</th>
                                <th class="text-center">{{ translate('action') }}</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($items as $item)
                                @php($link = $item['link'])
                                <tr>
                                    <td class="text-wrap" style="min-width: 14rem">
                                        <div class="fw-semibold">{{ $item['name'] }}</div>
                                        @if($item['variant'])
                                            <div class="fs-12 text-body-light">{{ $item['variant'] }}</div>
                                        @endif
                                        @if($item['last_ordered_at'])
                                            <div class="fs-12 text-body-light">{{ translate('last_ordered') }}: <span dir="ltr">{{ $item['last_ordered_at']->format('Y-m-d') }}</span></div>
                                        @endif
                                    </td>
                                    <td class="text-center">{{ $item['orders_count'] }}</td>
                                    <td>
                                        @if($link)
                                            {{ $link->product?->localized_name ?? translate('deleted_product') }} — <span dir="ltr">{{ WarehouseStock::formatQuantity($link->quantity) }}</span> {{ WarehouseUnit::ofProduct($link->product)->label() }}
                                        @else
                                            <span class="badge badge-warning text-bg-warning">{{ translate('not_linked_yet') }}</span>
                                            <div class="fs-12 text-body-light mt-1">{{ translate('until_linked_it_is_not_taken_out_of_the_warehouse') }}</div>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex gap-2 justify-content-center">
                                            <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#warehouse-easy-orders-link-modal"
                                                    data-item-name="{{ $item['name'] }}"
                                                    data-item-variant="{{ $item['variant'] }}"
                                                    data-product-id="{{ $link?->product_id }}"
                                                    data-quantity="{{ $link ? WarehouseStock::formatQuantity($link->quantity) : 1 }}">
                                                {{ $link ? translate('edit') : translate('link') }}
                                            </button>
                                            @if($link)
                                                <form action="{{ route('admin.warehouse.easy-orders-links.unlink') }}" method="post">
                                                    @csrf
                                                    <input type="hidden" name="item_name" value="{{ $item['name'] }}">
                                                    <input type="hidden" name="item_variant" value="{{ $item['variant'] }}">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="{{ translate('remove_link') }}" title="{{ translate('remove_link') }}">
                                                        <i class="fi fi-rr-trash"></i>
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex justify-content-end">{!! $items->links() !!}</div>
                @else
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_product_found'], ['image' => 'default'])
                @endif
            </div>
        </div>
    </div>

    <div class="modal fade" id="warehouse-easy-orders-link-modal" tabindex="-1" aria-labelledby="warehouse-easy-orders-link-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" action="{{ route('admin.warehouse.easy-orders-links.link') }}" class="modal-content">
                @csrf
                <input type="hidden" name="item_name">
                <input type="hidden" name="item_variant">
                <div class="modal-header">
                    <div>
                        <h3 class="modal-title" id="warehouse-easy-orders-link-title"></h3>
                        <div class="fs-12 text-body-light" id="warehouse-easy-orders-link-variant"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ translate('close') }}"></button>
                </div>
                <div class="modal-body d-flex flex-column gap-3">
                    <p class="fs-12 mb-0">{{ translate('choose_the_store_product_or_offer_one_piece_of_this_product_takes_out') }}</p>
                    <div>
                        <label class="form-label" for="warehouse-easy-orders-link-product">{{ translate('product') }}</label>
                        <select class="form-select" id="warehouse-easy-orders-link-product" name="product_id" required>
                            <option value="">{{ translate('select_product') }}</option>
                            @foreach($productOptions as $productOption)
                                <option value="{{ $productOption->id }}" data-other-name="{{ $productOption->name }}" data-unit="{{ WarehouseUnit::ofProduct($productOption)->label() }}">{{ $productOption->localized_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="warehouse-easy-orders-link-quantity">{{ translate('quantity_per_piece') }}</label>
                        <div class="d-flex gap-2 align-items-center">
                            <input type="number" class="form-control" id="warehouse-easy-orders-link-quantity" name="quantity" min="0.001" step="0.001" required style="max-width: 140px">
                            <span class="fs-12 text-body-light text-nowrap" id="warehouse-easy-orders-link-unit"></span>
                        </div>
                    </div>
                    <p class="fs-12 mb-0">{{ translate('offers_take_out_their_components_as_defined_in_offer_components') }}</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ translate('cancel') }}</button>
                    <button type="submit" class="btn btn-primary">{{ translate('save') }}</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('script')
    <script>
        (function () {
            const modal = document.getElementById('warehouse-easy-orders-link-modal');
            if (!modal) {
                return;
            }
            const form = modal.querySelector('form');
            const productSelect = modal.querySelector('#warehouse-easy-orders-link-product');
            const showUnit = function () {
                modal.querySelector('#warehouse-easy-orders-link-unit').textContent = productSelect.selectedOptions[0]?.dataset.unit ?? '';
            };
            $(productSelect).select2({
                dropdownParent: $(modal),
                width: '100%',
                dir: document.documentElement.dir || 'ltr',
                placeholder: productSelect.options[0].textContent,
                matcher: function (params, data) {
                    const searchValue = (params.term || '').trim().toLowerCase();
                    const searchableText = (data.text + ' ' + (data.element?.dataset.otherName ?? '')).toLowerCase();
                    return !searchValue || searchableText.includes(searchValue) ? data : null;
                },
            }).on('change', showUnit);
            $(modal).on('shown.bs.modal', function () {
                if (!productSelect.value) {
                    $(productSelect).select2('open');
                }
            });

            modal.addEventListener('show.bs.modal', function (event) {
                const trigger = event.relatedTarget;
                form.elements['item_name'].value = trigger?.dataset.itemName ?? '';
                form.elements['item_variant'].value = trigger?.dataset.itemVariant ?? '';
                form.elements['quantity'].value = trigger?.dataset.quantity ?? 1;
                $(productSelect).val(trigger?.dataset.productId ?? '').trigger('change');
                modal.querySelector('#warehouse-easy-orders-link-title').textContent = trigger?.dataset.itemName ?? '';
                modal.querySelector('#warehouse-easy-orders-link-variant').textContent = trigger?.dataset.itemVariant ?? '';
                showUnit();
            });
        })();
    </script>
@endpush
