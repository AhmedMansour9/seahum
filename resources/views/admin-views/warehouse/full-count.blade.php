@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
@endphp
@extends('layouts.admin.app')

@section('title', translate('full_stock_count'))

@section('content')
    <div class="content container-fluid">
        @include('admin-views.warehouse.partials._menu')

        <form action="{{ route('admin.warehouse.full-count.save') }}" method="post" id="warehouse-full-count-form"
              data-confirm-message="{{ translate('products_that_will_change') }}"
              data-confirm-question="{{ translate('save_the_count') }}"
              data-uncounted-message="{{ translate('products_not_counted_yet') }}"
              data-draft-key="warehouse-count-{{ auth('admin')->id() }}-{{ $warehouse->id }}"
              data-count-refused="{{ $outdatedProductIds ? 1 : 0 }}">
            @csrf
            <input type="hidden" name="sheet_movement_id" value="{{ $sheetMovementId }}">
            <input type="hidden" name="warehouse_id" value="{{ $warehouse->id }}">

            <div class="card">
                <div class="card-body d-flex flex-column gap-20">
                    <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                        <div>
                            <h3 class="mb-1">
                                {{ translate('full_stock_count') }}
                                <span class="badge text-dark bg-body-secondary fw-semibold rounded-50">{{ $products->count() }}</span>
                            </h3>
                            <p class="fs-12 text-body-light mb-0">{{ translate('write_what_you_counted_for_each_product_products_left_empty_do_not_change') }}</p>
                            <p class="fs-12 text-body-light mb-0">{{ translate('count_goods_packed_for_orders_that_have_not_left_yet_too') }}</p>
                        </div>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            @if($warehouses->count() > 1)
                                <select class="form-select w-auto" aria-label="{{ translate('warehouse') }}"
                                        onchange="window.location.href = this.value">
                                    @foreach($warehouses as $warehouseOption)
                                        <option value="{{ route('admin.warehouse.full-count', ['warehouse_id' => $warehouseOption->id]) }}" {{ $warehouseOption->id === $warehouse->id ? 'selected' : '' }}>{{ $warehouseOption->name }}</option>
                                    @endforeach
                                </select>
                            @endif
                            <input type="search" class="form-control flex-grow-1" style="min-width: 13rem; max-width: 20rem"
                                   id="warehouse-full-count-search"
                                   placeholder="{{ translate('search_by_product_name') }}"
                                   aria-label="{{ translate('search_by_product_name') }}">
                            <label class="d-flex align-items-center gap-2 fs-12 text-dark mb-0">
                                <input type="checkbox" class="form-check-input m-0" id="warehouse-full-count-only-uncounted">
                                {{ translate('only_not_counted_yet') }}
                            </label>
                        </div>
                    </div>

                    <div class="alert alert-info d-none align-items-center justify-content-between flex-wrap gap-2 mb-0" id="warehouse-full-count-draft">
                        <span class="fs-12">{{ translate('your_unsaved_count_was_restored') }}</span>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="warehouse-full-count-clear"
                                data-confirm-message="{{ translate('clear_everything_written_in_this_count') }}">{{ translate('start_over') }}</button>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-borderless align-middle mb-0">
                            <thead class="text-capitalize">
                            <tr>
                                <th>{{ translate('product') }}</th>
                                <th class="text-center d-none d-sm-table-cell">{{ translate('in_system') }}</th>
                                <th class="text-center">{{ translate('counted') }}</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($products as $product)
                                @php
                                    $quantity = (float)$product->warehouse_quantity;
                                    $unitLabel = WarehouseUnit::from($product->warehouse_unit)->label();
                                    $systemQuantity = WarehouseStock::formatQuantity($quantity);
                                @endphp
                                <tr data-count-row data-search="{{ mb_strtolower($product->localized_name . ' ' . $product->name) }}">
                                    <td class="text-wrap" style="min-width: 8rem">
                                        <div class="fs-14">{{ $product->localized_name }}</div>
                                        @if(in_array($product->id, $outdatedProductIds))
                                            <div class="fs-12 text-danger">{{ translate('moved_while_counting_count_it_again') }}</div>
                                        @endif
                                        @if(!$product->status)
                                            <div class="fs-12 text-body-light">{{ translate('hidden_on_website') }}</div>
                                        @endif
                                        <div class="fs-12 text-body-light d-sm-none">
                                            {{ translate('in_system') }}: <span dir="ltr" class="{{ $quantity < 0 ? 'text-danger' : '' }}">{{ $systemQuantity }}</span> {{ $unitLabel }}
                                        </div>
                                    </td>
                                    <td class="text-center d-none d-sm-table-cell">
                                        <span class="fw-semibold {{ $quantity < 0 ? 'text-danger' : ($quantity == 0 ? 'text-body-light' : 'text-dark') }}" dir="ltr">{{ $systemQuantity }}</span>
                                        <span class="fs-12 text-body-light">{{ $unitLabel }}</span>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex align-items-center justify-content-center gap-2">
                                            <input type="text" name="counts[{{ $product->id }}]" class="form-control form-control-sm text-center"
                                                   style="width: 6.5rem" inputmode="decimal" autocomplete="off" maxlength="9"
                                                   data-whole-number="{{ $product->warehouse_unit === WarehouseUnit::Piece->value ? 1 : 0 }}"
                                                   data-outdated="{{ in_array($product->id, $outdatedProductIds) ? 1 : 0 }}"
                                                   data-system-quantity="{{ $quantity }}"
                                                   aria-label="{{ translate('counted') }}: {{ $product->localized_name }}">
                                            <span class="fs-12 text-body-light">{{ $unitLabel }}</span>
                                        </div>
                                        <div class="fs-12 mt-1" data-count-difference dir="ltr"></div>
                                    </td>
                                </tr>
                            @endforeach
                            <tr id="warehouse-full-count-no-match" class="d-none">
                                <td colspan="3" class="text-center text-body-light py-4">{{ translate('no_products_match_the_search') }}</td>
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card-footer position-sticky bottom-0 bg-white border-top z-2">
                    <div class="d-flex flex-wrap align-items-center gap-2 justify-content-between">
                        <input type="text" name="note" maxlength="255" class="form-control flex-grow-1" style="min-width: 12rem; max-width: 28rem"
                               placeholder="{{ translate('note') }}" aria-label="{{ translate('note') }}">
                        <div class="d-flex align-items-center gap-3 ms-auto">
                            <span class="fs-12 text-body-light">
                                {{ translate('counted') }}: <span class="fw-semibold text-dark" id="warehouse-full-count-filled">0</span> / {{ $products->count() }}
                                · {{ translate('changes') }}: <span class="fw-semibold text-dark" id="warehouse-full-count-changed">0</span>
                            </span>
                            <button type="submit" class="btn btn-primary" id="warehouse-full-count-submit" disabled>{{ translate('save_count') }}</button>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
@endsection

@push('script')
    <script>
        'use strict';
        $(function () {
            const countForm = $('#warehouse-full-count-form');
            const countInputs = countForm.find('input[name^="counts["]');
            const noteInput = countForm.find('input[name="note"]');
            const sheetMovementInput = countForm.find('input[name="sheet_movement_id"]');
            const onlyUncountedInput = $('#warehouse-full-count-only-uncounted');
            const draftKey = countForm.data('draft-key');

            const formatQuantity = (value) => parseFloat(value.toFixed(3)).toString();

            // Arabic digits and decimal commas come from Arabic phone keyboards.
            function normalizeQuantity(value, isWholeNumber) {
                const digits = value
                    .replace(/[٠-٩]/g, digit => '٠١٢٣٤٥٦٧٨٩'.indexOf(digit))
                    .replace(/[٫,،]/g, '.')
                    .replace(/[^0-9.]/g, '');
                const [wholePart, ...decimalParts] = digits.split('.');
                if (isWholeNumber || decimalParts.length === 0) {
                    return wholePart.slice(0, 5);
                }
                return (wholePart || '0').slice(0, 5) + '.' + decimalParts.join('').slice(0, 3);
            }

            function saveDraft() {
                const counts = {};
                countInputs.each(function () {
                    if (this.value !== '') {
                        counts[this.name] = this.value;
                    }
                });
                if (Object.keys(counts).length === 0) {
                    localStorage.removeItem(draftKey);
                    return;
                }
                localStorage.setItem(draftKey, JSON.stringify({
                    sheetMovementId: sheetMovementInput.val(),
                    note: noteInput.val(),
                    counts: counts,
                }));
            }

            // The draft keeps the movement its sheet was opened at, unless the server has just checked the count and named what to recount.
            function restoreDraft() {
                const draft = JSON.parse(localStorage.getItem(draftKey) ?? 'null');
                if (!draft) {
                    return;
                }
                countInputs.each(function () {
                    if ($(this).data('outdated') !== 1) {
                        this.value = draft.counts[this.name] ?? '';
                    }
                });
                noteInput.val(draft.note);
                if (countForm.data('count-refused') !== 1) {
                    sheetMovementInput.val(draft.sheetMovementId);
                }
                saveDraft();
                $('#warehouse-full-count-draft').removeClass('d-none').addClass('d-flex');
            }

            function refreshSummary() {
                let filledCount = 0;
                let changedCount = 0;
                countInputs.each(function () {
                    const countInput = $(this);
                    const differenceLabel = countInput.closest('td').find('[data-count-difference]');
                    if (countInput.val() === '') {
                        differenceLabel.text('').removeClass('text-success text-danger text-body-light');
                        return;
                    }
                    filledCount++;
                    const difference = parseFloat(countInput.val()) - parseFloat(countInput.data('system-quantity'));
                    const roundedDifference = Math.round(difference * 1000) / 1000;
                    if (roundedDifference !== 0) {
                        changedCount++;
                    }
                    differenceLabel
                        .text(roundedDifference === 0 ? '✓' : (roundedDifference > 0 ? '+' : '') + formatQuantity(roundedDifference))
                        .toggleClass('text-success', roundedDifference > 0)
                        .toggleClass('text-danger', roundedDifference < 0)
                        .toggleClass('text-body-light', roundedDifference === 0);
                });
                $('#warehouse-full-count-filled').text(filledCount);
                $('#warehouse-full-count-changed').text(changedCount);
                $('#warehouse-full-count-submit').prop('disabled', filledCount === 0);
            }

            countInputs.on('input', function () {
                const quantity = normalizeQuantity(this.value, $(this).data('whole-number') === 1);
                if (quantity !== this.value) {
                    this.value = quantity;
                }
                refreshSummary();
                saveDraft();
            });
            noteInput.on('input', saveDraft);

            countInputs.on('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    const visibleInputs = countInputs.filter(':visible');
                    visibleInputs.eq(visibleInputs.index(this) + 1).trigger('focus');
                }
            });

            $('#warehouse-full-count-clear').on('click', function () {
                if (window.confirm($(this).data('confirm-message'))) {
                    localStorage.removeItem(draftKey);
                    window.location.reload();
                }
            });

            function filterRows() {
                const searchValue = $('#warehouse-full-count-search').val().trim().toLowerCase();
                const onlyUncounted = onlyUncountedInput.is(':checked');
                let visibleRows = 0;
                $('[data-count-row]').each(function () {
                    const isMatch = $(this).data('search').toString().includes(searchValue)
                        && (!onlyUncounted || $(this).find('input[name^="counts["]').val() === '');
                    $(this).toggleClass('d-none', !isMatch);
                    visibleRows += isMatch ? 1 : 0;
                });
                $('#warehouse-full-count-no-match').toggleClass('d-none', visibleRows > 0);
            }

            $('#warehouse-full-count-search').on('input', filterRows);
            onlyUncountedInput.on('change', filterRows);

            countForm.on('submit', function (event) {
                const changedCount = $('#warehouse-full-count-changed').text();
                if (!window.confirm(countForm.data('confirm-message') + ' ' + changedCount
                    + '\n' + countForm.data('uncounted-message') + ' ' + countInputs.filter(function () { return this.value === ''; }).length
                    + '\n' + countForm.data('confirm-question'))) {
                    event.preventDefault();
                    return;
                }
                countInputs.filter(function () {
                    return this.value === '';
                }).prop('disabled', true);
            });

            // Coming back with the browser's back button after a save shows this page as it was left.
            window.addEventListener('pageshow', function (event) {
                if (event.persisted) {
                    window.location.reload();
                }
            });

            restoreDraft();
            refreshSummary();
        });
    </script>
@endpush
