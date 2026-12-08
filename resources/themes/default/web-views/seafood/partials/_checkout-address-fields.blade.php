{{--
    Address fields shared by the shipping and billing forms. Field names and ids are the contract
    with SystemController::getChooseShippingAddressOther, so they are passed in, not derived.
--}}
@php
    $addressKind = $addressKind ?? 'shipping';
    $isBilling = $addressKind === 'billing';
    $isLocationPicker = !$isBilling && getWebConfig('map_api_status') == 1;
    $isFirstAddress = $savedAddresses->count() === 0;
    $defaultLocation = getWebConfig(name: 'default_location');
    $fieldNames = $isBilling ? [
        'name' => 'billing_contact_person_name', 'phone' => 'billing_phone', 'email' => 'billing_contact_email',
        'type' => 'billing_address_type', 'city' => 'billing_city', 'zip' => 'billing_zip',
        'address' => 'billing_address', 'latitude' => 'billing_latitude', 'longitude' => 'billing_longitude',
        'method' => 'billing_method_id', 'save' => 'save_address_billing', 'update' => 'update_billing_address',
    ] : [
        'name' => 'contact_person_name', 'phone' => 'phone', 'email' => 'email',
        'type' => 'address_type', 'city' => 'city', 'zip' => 'zip',
        'address' => 'address', 'latitude' => 'latitude', 'longitude' => 'longitude',
        'method' => 'shipping_method_id', 'save' => 'save_address', 'update' => 'update_address',
    ];
    $fieldIds = $isBilling ? array_merge($fieldNames, ['save' => 'save_address_billing']) : [
        'name' => 'name', 'phone' => 'phone', 'email' => 'email', 'type' => 'address_type',
        'city' => 'city', 'zip' => $zipRestrictStatus ? 'select2-zip-container' : 'zip', 'address' => 'address',
        'latitude' => 'latitude', 'longitude' => 'longitude', 'method' => 'shipping_method_id', 'save' => 'save_address',
    ];
    if ($isBilling && $zipRestrictStatus) {
        $fieldIds['zip'] = 'billing_zip';
    }
@endphp

@if(!$isFirstAddress)
    <ul class="sf-choice-list" role="radiogroup" aria-label="{{ translate('saved_address') }}">
        @foreach($savedAddresses as $savedAddress)
            <li>
                <label class="sf-choice">
                    <input type="radio" name="sf_{{ $addressKind }}_address_choice" class="sf-address-choice"
                           data-address-kind="{{ $addressKind }}" data-address="{{ json_encode($savedAddress->only(['id', 'contact_person_name', 'phone', 'email', 'address_type', 'country', 'city', 'zip', 'address', 'floor', 'apartment', 'latitude', 'longitude'])) }}"
                           @checked($loop->first)>
                    <span class="sf-choice-dot" aria-hidden="true"></span>
                    <span class="sf-choice-body">
                        <span class="sf-choice-title">{{ translate($savedAddress->address_type) }}</span>
                        <span class="sf-choice-text">{{ $savedAddress->contact_person_name }} · <bdi dir="ltr">{{ $savedAddress->phone }}</bdi></span>
                        <span class="sf-choice-text">{{ getShippingAddressLine($savedAddress) }}</span>
                    </span>
                </label>
            </li>
        @endforeach
        <li>
            <label class="sf-choice">
                <input type="radio" name="sf_{{ $addressKind }}_address_choice" class="sf-address-choice" data-address-kind="{{ $addressKind }}" data-address="">
                <span class="sf-choice-dot" aria-hidden="true"></span>
                <span class="sf-choice-body">
                    <span class="sf-choice-title">{{ translate('add_new_address') }}</span>
                    <span class="sf-choice-text">{{ translate('use_a_different_address_for_this_order') }}</span>
                </span>
            </label>
        </li>
    </ul>
@endif

<div class="sf-form-grid">
    <div>
        <label class="sf-form-label" for="{{ $fieldIds['name'] }}">{{ translate('Name') }} <span class="sf-required">*</span></label>
        <input type="text" class="sf-filter-field" name="{{ $fieldNames['name'] }}" id="{{ $fieldIds['name'] }}" autocomplete="name" @required($isFirstAddress)>
    </div>
    <div>
        <label class="sf-form-label" for="{{ $fieldIds['phone'] }}">{{ translate('phone') }} <span class="sf-required">*</span></label>
        <input type="tel" class="sf-filter-field" name="{{ $fieldNames['phone'] }}" id="{{ $fieldIds['phone'] }}" autocomplete="tel" dir="ltr" @required($isFirstAddress)>
    </div>

    <input type="hidden" name="{{ $fieldNames['type'] }}" id="{{ $fieldIds['type'] }}" value="home">

    @if($isBilling)
        @unless(auth('customer')->check())
            <div class="sf-form-full">
                <label class="sf-form-label" for="{{ $fieldIds['email'] }}">{{ translate('email') }} <span class="sf-required">*</span></label>
                <input type="email" class="sf-filter-field" name="{{ $fieldNames['email'] }}" id="{{ $fieldIds['email'] }}" autocomplete="email" dir="ltr" @required($isFirstAddress)>
            </div>
        @endunless
        <div class="sf-form-full">
            <label class="sf-form-label" for="{{ $fieldIds['city'] }}">{{ translate('city') }} <span class="sf-required">*</span></label>
            <input type="text" class="sf-filter-field" name="{{ $fieldNames['city'] }}" id="{{ $fieldIds['city'] }}" autocomplete="address-level2" @required($isFirstAddress)>
        </div>
    @else
        <input type="hidden" name="{{ $fieldNames['city'] }}" id="{{ $fieldIds['city'] }}" value="">
    @endif

    @if($zipRestrictStatus)
        <div class="sf-form-full">
            <label class="sf-form-label" for="{{ $fieldIds['zip'] }}">{{ translate('zip_code') }} <span class="sf-required">*</span></label>
            <select class="sf-filter-field" name="{{ $fieldNames['zip'] }}" id="{{ $fieldIds['zip'] }}" @required(!$isBilling)>
                @forelse($zipCodes as $zipCode)
                    <option value="{{ $zipCode->zipcode }}">{{ $zipCode->zipcode }}</option>
                @empty
                    <option value="">{{ translate('no_zip_to_deliver') }}</option>
                @endforelse
            </select>
        </div>
    @else
        <input type="hidden" name="{{ $fieldNames['zip'] }}" id="{{ $fieldIds['zip'] }}" value="">
    @endif

    @if($isLocationPicker)
        {{-- The delivery location is the point picked on the map; its address text is filled from the map. --}}
        <div class="sf-form-full sf-location-picker location-map-canvas-area" id="sf-location-picker">
            <div class="sf-location-picker-head">
                <span class="sf-form-label" style="margin: 0;">{{ translate('delivery_location') }} <span class="sf-required">*</span></span>
                <button type="button" class="sf-btn-sm sf-use-my-location">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3.5"></circle><path d="M12 2v3M12 19v3M2 12h3M19 12h3"></path></svg>
                    {{ translate('use_my_current_location') }}
                </button>
            </div>
            <p class="sf-location-blocked" role="status" hidden>
                {{ translate('location_access_is_blocked_allow_it_from_your_browser_settings_or_tap_your_place_on_the_map') }}
            </p>
            <input id="pac-input" class="sf-filter-field sf-map-search" type="text"
                   title="{{ translate('search_your_location_here') }}" placeholder="{{ translate('search_for_your_area_or_street') }}">
            <div class="sf-map-canvas" id="location_map_canvas"></div>
            <p class="sf-location-picked" aria-live="polite">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21s-6.5-5.6-6.5-10a6.5 6.5 0 0 1 13 0c0 4.4-6.5 10-6.5 10Z"></path><circle cx="12" cy="11" r="2.4"></circle></svg>
                <span class="sf-location-picked-text" data-empty-text="{{ translate('tap_the_map_or_use_your_current_location') }}">{{ translate('tap_the_map_or_use_your_current_location') }}</span>
            </p>
            <button type="button" class="sf-text-link sf-type-address-instead">{{ translate('write_the_address_instead') }}</button>
            {{-- Shown when the customer prefers typing, or when the map cannot load. --}}
            <textarea class="sf-filter-field sf-typed-address" rows="3" hidden
                      aria-label="{{ translate('address') }}" placeholder="{{ translate('street_building_floor_and_apartment') }}"></textarea>
            <input type="hidden" name="{{ $fieldNames['address'] }}" id="{{ $fieldIds['address'] }}" value=""
                   @required($isFirstAddress) data-invalid-target="#sf-location-picker">
            <span class="sf-map-alert map-address-alert">{{ translate('note') }}: {{ translate('you_need_to_select_address_from_your_selected_country') }}</span>
        </div>
    @else
        <div class="sf-form-full">
            <label class="sf-form-label" for="{{ $fieldIds['address'] }}">{{ translate('address') }} <span class="sf-required">*</span></label>
            <textarea class="sf-filter-field" name="{{ $fieldNames['address'] }}" id="{{ $fieldIds['address'] }}" autocomplete="street-address" rows="3"
                      placeholder="{{ translate('street_building_floor_and_apartment') }}" style="min-height: 84px;" @required($isFirstAddress)></textarea>
            <span class="sf-map-alert map-address-alert">{{ translate('note') }}: {{ translate('you_need_to_select_address_from_your_selected_country') }}</span>
        </div>
    @endif

    @unless($isBilling)
        {{-- Floor is needed to deliver; apartment is optional (houses and villas have none). --}}
        <div>
            <label class="sf-form-label" for="floor">{{ translate('floor_number') }} <span class="sf-required">*</span></label>
            <input type="text" class="sf-filter-field" name="floor" id="floor" maxlength="50" placeholder="{{ translate('floor_number_example') }}" required>
        </div>
        <div>
            <label class="sf-form-label" for="apartment">{{ translate('apartment_number') }}</label>
            <input type="text" class="sf-filter-field" name="apartment" id="apartment" maxlength="50" placeholder="{{ translate('apartment_number_example') }}">
        </div>
    @endunless

    <input type="hidden" name="{{ $fieldNames['latitude'] }}" id="{{ $fieldIds['latitude'] }}" value="{{ $defaultLocation ? $defaultLocation['lat'] : 0 }}">
    <input type="hidden" name="{{ $fieldNames['longitude'] }}" id="{{ $fieldIds['longitude'] }}" value="{{ $defaultLocation ? $defaultLocation['lng'] : 0 }}">
    <input type="hidden" name="{{ $fieldNames['method'] }}" id="{{ $fieldIds['method'] }}" value="0" class="sf-address-method-id">

    @if(auth('customer')->check())
        <div class="sf-form-full">
            <label class="sf-check">
                <input type="checkbox" class="sf-address-save" id="{{ $fieldIds['save'] }}" name="{{ $fieldNames['save'] }}"
                       data-save-name="{{ $fieldNames['save'] }}" data-update-name="{{ $fieldNames['update'] }}"
                       data-save-label="{{ translate('save_this_Address') }}" data-update-label="{{ translate('Update_this_Address') }}" checked>
                <span class="sf-check-box" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12.5 4.5 4.5L19 7.5"></path></svg></span>
                <span class="sf-check-label sf-address-save-label">{{ translate('save_this_Address') }}</span>
            </label>
        </div>
    @endif
</div>
