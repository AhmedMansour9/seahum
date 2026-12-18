@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
@endphp
@extends('layouts.admin.app')

@section('title', translate('offer_components'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <div class="card">
            <div class="card-body d-flex flex-column gap-20">
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                    <div>
                        <h3 class="mb-1">{{ translate('offer_components') }}</h3>
                        <p class="mb-0 fs-12">{{ translate('an_offer_takes_its_components_out_of_the_warehouse_instead_of_itself') }}</p>
                    </div>
                    <form action="{{ url()->current() }}" method="GET" class="d-flex flex-wrap gap-2 align-items-center">
                        <div class="input-group flex-grow-1" style="min-width: 13rem;">
                            <input type="search" name="searchValue" class="form-control" value="{{ request('searchValue') }}"
                                   placeholder="{{ translate('search_any_product_to_define_its_components') }}" aria-label="{{ translate('search') }}">
                            <button type="submit" class="btn btn-primary">{{ translate('search') }}</button>
                        </div>
                    </form>
                </div>

                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <a class="btn btn-sm {{ request()->boolean('undefined') ? 'btn-outline-primary' : 'btn-primary' }}" href="{{ route('admin.warehouse.components') }}">{{ translate('all_offers') }}</a>
                    <a class="btn btn-sm {{ request()->boolean('undefined') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.warehouse.components', ['undefined' => 1]) }}">
                        {{ translate('not_defined_yet') }}
                        @if($undefinedOffersCount > 0)
                            <span class="badge badge-danger text-bg-danger rounded-pill ms-1">{{ $undefinedOffersCount }}</span>
                        @endif
                    </a>
                </div>

                @if($offers->count() > 0)
                    <div class="table-responsive">
                        <table class="table table-borderless align-middle">
                            <thead class="text-capitalize">
                            <tr>
                                <th>{{ translate('offer') }}</th>
                                <th>{{ translate('takes_out_of_the_warehouse_per_piece') }}</th>
                                <th class="text-center">{{ translate('action') }}</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($offers as $offer)
                                @php($components = $offer->warehouseComponents->map(fn ($component) => ['product_id' => $component->component_product_id, 'quantity' => WarehouseStock::formatQuantity($component->quantity)])->values())
                                <tr>
                                    <td class="fw-semibold">{{ $offer->localized_name }}</td>
                                    <td>
                                        @if($offer->warehouseComponents->isEmpty())
                                            <span class="badge badge-warning text-bg-warning">{{ translate('not_defined_yet') }}</span>
                                            <div class="fs-12 text-body-light mt-1">{{ translate('until_defined_each_piece_counts_as_one_unit_of_itself') }}</div>
                                        @else
                                            <ul class="list-unstyled mb-0">
                                                @foreach($offer->warehouseComponents as $component)
                                                    <li>{{ $component->componentProduct?->localized_name ?? translate('deleted_product') }} — <span dir="ltr">{{ WarehouseStock::formatQuantity($component->quantity) }}</span> {{ WarehouseUnit::ofProduct($component->componentProduct)->label() }}</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#warehouse-components-modal"
                                                data-action="{{ route('admin.warehouse.components.update', ['productId' => $offer->id]) }}"
                                                data-offer-id="{{ $offer->id }}"
                                                data-offer-name="{{ $offer->localized_name }}"
                                                data-components="{{ $components->toJson() }}">
                                            {{ $offer->warehouseComponents->isEmpty() ? translate('define_components') : translate('edit') }}
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex justify-content-end">{!! $offers->links() !!}</div>
                @else
                    @include('layouts.admin.partials._empty-state', ['text' => 'no_product_found'], ['image' => 'default'])
                @endif
            </div>
        </div>
    </div>

    <div class="modal fade" id="warehouse-components-modal" tabindex="-1" aria-labelledby="warehouse-components-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <form method="post" class="modal-content">
                @csrf
                <div class="modal-header">
                    <h3 class="modal-title" id="warehouse-components-title"></h3>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ translate('close') }}"></button>
                </div>
                <div class="modal-body d-flex flex-column gap-3">
                    <p class="fs-12 mb-0">{{ translate('write_what_one_piece_of_this_offer_takes_out_of_the_warehouse_gifts_included') }}</p>
                    <div class="d-flex flex-column gap-2" id="warehouse-components-rows"></div>
                    <div>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="warehouse-components-add">{{ translate('add_component') }}</button>
                    </div>
                    <p class="fs-12 mb-0">{{ translate('remove_all_components_to_count_the_offer_as_a_plain_product_again') }}</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ translate('cancel') }}</button>
                    <button type="submit" class="btn btn-primary">{{ translate('save') }}</button>
                </div>
            </form>
        </div>
    </div>

    <template id="warehouse-component-row-template">
        <div class="d-flex flex-wrap gap-2 align-items-center" data-component-row>
            <div style="flex: 1 1 14rem; min-width: 0">
            <select class="form-select" data-field="product_id" required aria-label="{{ translate('component') }}">
                <option value="">{{ translate('select_product') }}</option>
                @foreach($componentOptions as $componentOption)
                    <option value="{{ $componentOption->id }}" data-other-name="{{ $componentOption->name }}" data-unit="{{ WarehouseUnit::ofProduct($componentOption)->label() }}">{{ $componentOption->localized_name }}</option>
                @endforeach
            </select>
            </div>
            <input type="number" class="form-control w-auto" data-field="quantity" min="0.001" step="0.001" required
                   placeholder="{{ translate('quantity') }}" aria-label="{{ translate('quantity') }}" style="max-width: 120px">
            <span class="fs-12 text-body-light text-nowrap" data-component-unit style="min-width: 2.5rem"></span>
            <button type="button" class="btn btn-sm btn-outline-danger" data-remove-row aria-label="{{ translate('delete') }}">
                <i class="fi fi-rr-trash"></i>
            </button>
        </div>
    </template>
@endsection

@push('script')
    <script>
        (function () {
            const modal = document.getElementById('warehouse-components-modal');
            if (!modal) {
                return;
            }
            const rows = modal.querySelector('#warehouse-components-rows');
            const template = document.getElementById('warehouse-component-row-template');
            let offerId = '';

            function renumberRows() {
                rows.querySelectorAll('[data-component-row]').forEach(function (row, index) {
                    row.querySelector('[data-field="product_id"]').name = 'components[' + index + '][product_id]';
                    row.querySelector('[data-field="quantity"]').name = 'components[' + index + '][quantity]';
                });
            }

            function addRow(component) {
                const row = template.content.firstElementChild.cloneNode(true);
                const productSelect = row.querySelector('[data-field="product_id"]');
                productSelect.querySelector('option[value="' + offerId + '"]')?.remove();
                const showUnit = function () {
                    row.querySelector('[data-component-unit]').textContent = productSelect.selectedOptions[0]?.dataset.unit ?? '';
                };
                productSelect.value = component?.product_id ?? '';
                row.querySelector('[data-field="quantity"]').value = component?.quantity ?? '';
                rows.appendChild(row);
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
                showUnit();
                renumberRows();
                return productSelect;
            }

            modal.addEventListener('show.bs.modal', function (event) {
                const trigger = event.relatedTarget;
                offerId = trigger?.dataset.offerId ?? '';
                modal.querySelector('form').action = trigger?.dataset.action ?? '';
                modal.querySelector('#warehouse-components-title').textContent = trigger?.dataset.offerName ?? '';
                rows.innerHTML = '';
                const components = JSON.parse(trigger?.dataset.components || '[]');
                components.length ? components.forEach(addRow) : addRow(null);
            });

            modal.querySelector('#warehouse-components-add').addEventListener('click', function () {
                $(addRow(null)).select2('open');
            });

            rows.addEventListener('click', function (event) {
                const removeButton = event.target.closest('[data-remove-row]');
                if (removeButton) {
                    removeButton.closest('[data-component-row]').remove();
                    renumberRows();
                }
            });
        })();
    </script>
@endpush
