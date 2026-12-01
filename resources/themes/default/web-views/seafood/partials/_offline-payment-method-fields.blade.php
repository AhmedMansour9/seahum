{{-- Online transfer (offline payment method) details and form fields, loaded into the checkout payment popup. --}}
@if ($method)
    @php($isScreenshotRequired = $method->requiresPaymentScreenshot())
    <input type="hidden" value="offline_payment" name="payment_method">
    <input type="hidden" value="{{ $method['id'] }}" name="method_id">

    <div class="sf-transfer-amount">
        <span>{{ translate('amount_to_transfer') }}</span>
        <strong><bdi dir="ltr">{{ webCurrencyConverter(amount: $totalOfflineAmount) }}</bdi></strong>
    </div>

    @if(count($method['method_fields']) > 0)
        <div class="sf-transfer-details">
            <span class="sf-transfer-details-title">{{ translate('transfer_to') }} {{ $method['method_name'] }}</span>
            @foreach ($method['method_fields'] as $methodField)
                <div class="sf-transfer-detail">
                    <div class="sf-transfer-detail-text">
                        <span class="sf-transfer-detail-label">{{ translate($methodField['input_name']) }}</span>
                        <bdi class="sf-transfer-detail-value" dir="auto">{{ $methodField['input_data'] }}</bdi>
                    </div>
                    <button type="button" class="sf-copy-btn" data-copy-text="{{ $methodField['input_data'] }}"
                            data-copied-label="{{ translate('copied') }}" aria-label="{{ translate('copy') }} {{ translate($methodField['input_name']) }}">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2.5"></rect><path d="M5 15V6a2 2 0 0 1 2-2h9"></path></svg>
                        <span class="sf-copy-btn-label">{{ translate('copy') }}</span>
                    </button>
                </div>
            @endforeach
        </div>
    @endif

    @if(count($method['method_informations']) > 0)
        <div class="sf-transfer-fields">
            @foreach ($method['method_informations'] as $information)
                @php($inputId = 'sf-offline-' . $loop->index)
                <div>
                    <label class="sf-form-label" for="{{ $inputId }}">
                        {{ translate($information['customer_input']) }}
                        @if($information['is_required'] == 1)<span class="sf-required">*</span>@endif
                    </label>
                    <input type="text" class="sf-filter-field" id="{{ $inputId }}" name="{{ $information['customer_input'] }}"
                           placeholder="{{ translate($information['customer_placeholder']) }}" @required($information['is_required'] == 1)>
                </div>
            @endforeach
        </div>
    @endif

    <div class="sf-transfer-proof">
        <span class="sf-form-label">
            {{ translate('transfer_screenshot') }}
            @if($isScreenshotRequired)<span class="sf-required">*</span>@endif
        </span>
        <label class="sf-transfer-proof-drop" for="sf-offline-payment-proof">
            <img class="sf-transfer-proof-preview" alt="" hidden>
            <span class="sf-transfer-proof-empty">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="3"></rect><circle cx="9" cy="10" r="1.8"></circle><path d="m21 16-5-5-7 7"></path></svg>
                <span>{{ translate('upload_the_transfer_screenshot') }}</span>
            </span>
        </label>
        <input type="file" class="sr-only" id="sf-offline-payment-proof" name="payment_proof" accept="image/*"
               data-required-message="{{ translate('please_upload_the_transfer_screenshot') }}" data-required="{{ $isScreenshotRequired ? 1 : 0 }}">
        @if($isScreenshotRequired)
            <p class="sf-field-hint">{{ translate('your_order_is_confirmed_after_we_check_the_transfer_screenshot') }}</p>
        @endif
    </div>

    <div>
        <label class="sf-form-label" for="sf-offline-payment-note">{{ translate('payment_note') }}</label>
        <textarea class="sf-filter-field sf-transfer-note" id="sf-offline-payment-note" name="payment_note" rows="3" placeholder="{{ translate('insert_note') }}"></textarea>
    </div>

    <div class="sf-transfer-actions">
        <button type="button" class="sf-btn-sm" data-sf-modal-close>{{ translate('close') }}</button>
        <button type="submit" class="sf-btn-block sf-transfer-submit">{{ translate('confirm_order') }}</button>
    </div>
@endif
