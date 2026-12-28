<div class="modal fade" id="order-exchange-modal" tabindex="-1" aria-labelledby="order-exchange-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <form action="{{ route('admin.orders.exchange', ['id' => $order['id']]) }}" method="POST" class="modal-content shadow-lg" id="order-exchange-form">
            @csrf
            <div class="modal-header">
                <h3 class="modal-title" id="order-exchange-modal-title">{{ translate('exchange_items_of_order') }} #{{ $order['id'] }}</h3>
                <button type="button" class="btn btn-circle border-0 fs-12 text-body bg-section2 shadow-none" style="--size: 2rem;" data-bs-dismiss="modal" aria-label="{{ translate('close') }}">
                    <i class="fi fi-sr-cross d-flex"></i>
                </button>
            </div>
            <div class="modal-body">
                <h4 class="mb-1">{{ translate('what_the_customer_gives_back') }}</h4>
                <p class="fs-12 mb-3">{{ translate('write_how_many_the_customer_gives_back_of_each_item') }}</p>
                <div class="d-flex flex-column gap-2 mb-4">
                    @foreach($exchangeableLines as $line)
                        <div class="d-flex flex-wrap gap-2 align-items-center bg-section rounded px-12 py-10">
                            <label class="text-break" style="flex: 1 1 12rem; min-width: 0" for="exchange-returned-{{ $line['id'] }}">
                                <span class="fw-semibold">{{ $line['name'] }}</span>
                                @if($line['variant'])
                                    <span class="fs-12 text-muted">({{ $line['variant'] }})</span>
                                @endif
                                <span class="d-block fs-12 text-muted">{{ translate('unit_price') }}: {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $line['unit_price']), currencyCode: getCurrencyCode()) }}</span>
                            </label>
                            <div class="d-flex align-items-center gap-2">
                                <input type="number" class="form-control text-center" style="width: 5.5rem" id="exchange-returned-{{ $line['id'] }}" name="returned[{{ $line['id'] }}]"
                                       min="0" max="{{ $line['quantity'] }}" step="1" value="{{ old('returned.' . $line['id'], 0) }}" required
                                       data-exchange-returned data-unit-price="{{ round(usdToDefaultCurrency(amount: $line['unit_price']), 2) }}">
                                <span class="fs-12 text-nowrap">{{ translate('of') }} {{ $line['quantity'] }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>

                <h4 class="mb-3">{{ translate('what_the_customer_takes_instead') }}</h4>
                <div class="d-flex flex-column gap-2 mb-2" id="order-exchange-products"></div>
                <button type="button" class="btn btn-outline-primary btn-sm mb-4" id="order-exchange-add-product">
                    <i class="fi fi-rr-plus-small"></i> {{ translate('add_product') }}
                </button>

                <div class="row g-3 mb-3">
                    <div class="col-sm-6">
                        <label class="form-label" for="order-exchange-credit">{{ translate('value_of_what_the_customer_gives_back') }}</label>
                        <input type="number" class="form-control" id="order-exchange-credit" name="credit" min="0" step="0.01" value="{{ old('credit', 0) }}" required>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="order-exchange-shipping">{{ translate('shipping_cost') }}</label>
                        <input type="number" class="form-control" id="order-exchange-shipping" name="shipping_cost" min="0" step="0.01" value="{{ old('shipping_cost', 0) }}">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="order-exchange-note">{{ translate('order_note') }}</label>
                        <textarea class="form-control" id="order-exchange-note" name="note" rows="2" maxlength="500">{{ old('note') }}</textarea>
                    </div>
                </div>

                <div class="bg-section rounded px-12 py-10 d-flex flex-column gap-2" aria-live="polite">
                    <div class="d-flex justify-content-between gap-3">
                        <span>{{ translate('value_of_the_new_products') }}</span>
                        <span dir="ltr" id="order-exchange-goods">0</span>
                    </div>
                    <div class="d-flex justify-content-between gap-3 fw-bold" id="order-exchange-due-row">
                        <span>{{ translate('the_customer_pays') }}</span>
                        <span dir="ltr" id="order-exchange-due">0</span>
                    </div>
                    <div class="d-flex justify-content-between gap-3 fw-bold text-danger d-none" id="order-exchange-refund-row">
                        <span>{{ translate('give_back_to_the_customer') }}</span>
                        <span dir="ltr" id="order-exchange-refund">0</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ translate('cancel') }}</button>
                <button type="submit" class="btn btn-primary">{{ translate('create_exchange_order') }}</button>
            </div>
        </form>
    </div>
</div>

<template id="order-exchange-product-template">
    <div class="d-flex flex-wrap gap-2 align-items-end" data-exchange-product>
        <div style="flex: 1 1 14rem; min-width: 0">
            <select class="form-select" data-role="option" required aria-label="{{ translate('product') }}">
                <option value="">{{ translate('select_product') }}</option>
                @foreach($exchangeProductOptions as $option)
                    <option value="{{ $option['id'] }}|{{ $option['variant'] }}" data-id="{{ $option['id'] }}" data-variant="{{ $option['variant'] }}"
                            data-price="{{ round(usdToDefaultCurrency(amount: $option['price']), 2) }}">{{ $option['name'] }}{{ $option['variant'] ? ' (' . $option['variant'] . ')' : '' }}</option>
                @endforeach
            </select>
            <input type="hidden" data-field="id">
            <input type="hidden" data-field="variant">
        </div>
        <label class="fs-12 mb-0" style="width: 5rem">
            {{ translate('quantity') }}
            <input type="number" class="form-control mt-1" data-field="quantity" min="1" max="9999" step="1" required>
        </label>
        <label class="fs-12 mb-0" style="width: 7rem">
            {{ translate('unit_price') }}
            <input type="number" class="form-control mt-1" data-field="price" min="0" step="0.01" required>
        </label>
        <button type="button" class="btn btn-sm btn-outline-danger" data-remove-product aria-label="{{ translate('delete') }}">
            <i class="fi fi-rr-trash"></i>
        </button>
    </div>
</template>

@push('script')
    <script>
        'use strict';
        (function () {
            const modal = document.getElementById('order-exchange-modal');
            const form = document.getElementById('order-exchange-form');
            const rows = document.getElementById('order-exchange-products');
            const template = document.getElementById('order-exchange-product-template');
            const creditInput = document.getElementById('order-exchange-credit');
            const shippingInput = document.getElementById('order-exchange-shipping');
            const returnedInputs = form.querySelectorAll('[data-exchange-returned]');
            const previousProducts = @json(array_values(old('products', [])));
            const hasPreviousInput = previousProducts.length > 0;
            let isCreditEdited = hasPreviousInput;

            const numberOf = function (input) {
                return Math.max(parseFloat(input.value) || 0, 0);
            };
            const formatAmount = function (amount) {
                return amount.toLocaleString('en-US', {maximumFractionDigits: 2});
            };

            function getReturnedValue() {
                return Array.from(returnedInputs).reduce((total, input) => total + numberOf(input) * parseFloat(input.dataset.unitPrice), 0);
            }

            function refreshTotals() {
                const returnedValue = Math.round(getReturnedValue() * 100) / 100;
                creditInput.max = returnedValue;
                if (!isCreditEdited) {
                    creditInput.value = returnedValue;
                }
                const goodsAmount = Array.from(rows.children).reduce((total, row) =>
                    total + numberOf(row.querySelector('[data-field="quantity"]')) * numberOf(row.querySelector('[data-field="price"]')), 0);
                const balance = Math.round((goodsAmount + numberOf(shippingInput) - numberOf(creditInput)) * 100) / 100;
                document.getElementById('order-exchange-goods').textContent = formatAmount(goodsAmount);
                document.getElementById('order-exchange-due').textContent = formatAmount(Math.max(balance, 0));
                document.getElementById('order-exchange-refund').textContent = formatAmount(Math.max(-balance, 0));
                document.getElementById('order-exchange-refund-row').classList.toggle('d-none', balance >= 0);
                returnedInputs[0]?.setCustomValidity(returnedValueIsEmpty() ? @json(translate('choose_what_the_customer_gives_back')) : '');
            }

            function returnedValueIsEmpty() {
                return Array.from(returnedInputs).every((input) => numberOf(input) === 0);
            }

            function renumberRows() {
                Array.from(rows.children).forEach(function (row, index) {
                    row.querySelectorAll('[data-field]').forEach(function (input) {
                        input.name = 'products[' + index + '][' + input.dataset.field + ']';
                    });
                    row.querySelector('[data-remove-product]').disabled = rows.children.length === 1;
                });
            }

            function addRow(product) {
                const row = template.content.firstElementChild.cloneNode(true);
                const optionSelect = row.querySelector('[data-role="option"]');
                const field = (name) => row.querySelector('[data-field="' + name + '"]');
                optionSelect.value = product ? product.id + '|' + (product.variant ?? '') : '';
                field('id').value = product?.id ?? '';
                field('variant').value = product?.variant ?? '';
                field('quantity').value = product?.quantity ?? 1;
                field('price').value = product?.price ?? '';
                rows.appendChild(row);
                $(optionSelect).select2({
                    dropdownParent: $(modal),
                    width: '100%',
                    dir: document.documentElement.dir || 'ltr',
                    placeholder: optionSelect.options[0].textContent,
                }).on('change', function () {
                    const option = optionSelect.selectedOptions[0];
                    field('id').value = option?.dataset.id ?? '';
                    field('variant').value = option?.dataset.variant ?? '';
                    field('price').value = option?.dataset.price ?? '';
                    refreshTotals();
                });
                renumberRows();
                refreshTotals();
            }

            document.getElementById('order-exchange-add-product').addEventListener('click', () => addRow(null));
            rows.addEventListener('click', function (event) {
                const removeButton = event.target.closest('[data-remove-product]');
                if (removeButton) {
                    removeButton.closest('[data-exchange-product]').remove();
                    renumberRows();
                    refreshTotals();
                }
            });
            creditInput.addEventListener('input', function () {
                isCreditEdited = true;
            });
            form.addEventListener('input', refreshTotals);
            form.addEventListener('submit', function () {
                form.querySelector('[type="submit"]').disabled = true;
            });

            hasPreviousInput ? previousProducts.forEach(addRow) : addRow(null);
            if (hasPreviousInput) {
                window.addEventListener('load', () => bootstrap.Modal.getOrCreateInstance(modal).show());
            }
        })();
    </script>
@endpush
