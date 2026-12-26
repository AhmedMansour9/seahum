@extends('layouts.front-end.seafood')

@section('title', translate('checkout'))

@push('css_or_js')
    @include('web-views.seafood.partials._styles')

    @include('web-views.seafood.partials._checkout-styles')
@endpush

@section('content')
    @php
        $billingInputByCustomer = getWebConfig(name: 'billing_input_by_customer');
        $savedAddresses = \App\Models\ShippingAddress::where(['customer_id' => auth('customer')->id(), 'is_guest' => 0])->get();
        $isGuestCheckout = !auth('customer')->check() && $web_config['guest_checkout_status'];
    @endphp

    <div style="background: #FFFFFF;">

        @include('web-views.seafood.partials._topbar')

        @include('web-views.seafood.partials._header', ['activeNavKey' => 'products'])

        <main>
            <section class="sf-gutter sf-checkout-page" style="max-width: 1240px; margin: 0 auto; padding: clamp(24px, 3.5vw, 36px) 20px clamp(44px, 7vw, 86px);">

                @include('web-views.seafood.partials._breadcrumb', [
                    'breadcrumbItems' => [
                        ['label' => translate('shopping_cart'), 'url' => route('shop-cart')],
                        ['label' => translate('checkout')],
                    ],
                ])

                @include('web-views.seafood.partials._checkout-steps', ['checkoutStep' => 2])

                <div class="sf-checkout-layout">
                    <div class="sf-checkout-main">
                        <h1 class="sf-page-title">{{ translate('checkout') }}</h1>

                        @if($physical_product_view)
                            <input type="hidden" id="physical_product" name="physical_product" value="yes">

                            <form class="sf-panel" id="address-form" method="post" novalidate>
                                <h2 class="sf-panel-title">{{ translate('shipping_address') }}</h2>
                                @include('web-views.seafood.partials._checkout-address-fields', [
                                    'addressKind' => 'shipping',
                                    'savedAddresses' => $savedAddresses,
                                    'zipRestrictStatus' => $zip_restrict_status,
                                    'zipCodes' => $zip_codes,
                                ])
                            </form>
                        @endif

                        {{-- Orders with physical items are always billed to the shipping address, so the billing form is only asked for digital-only carts. --}}
                        @if($billingInputByCustomer && !$physical_product_view)
                            <div class="sf-panel">
                                <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 16px;">
                                    <h2 class="sf-panel-title" style="margin: 0;">{{ translate('billing_address') }}</h2>
                                </div>

                                <p class="sf-summary-saved" style="margin-bottom: 16px;">
                                    {{ translate('When you input all the required information and save or update it, this billing address will be stored for future purchases.') }}
                                </p>

                                <form id="billing-address-form" method="post" novalidate>
                                    @include('web-views.seafood.partials._checkout-address-fields', [
                                        'addressKind' => 'billing',
                                        'savedAddresses' => $savedAddresses,
                                        'zipRestrictStatus' => $zip_restrict_status,
                                        'zipCodes' => $zip_codes,
                                    ])
                                </form>
                            </div>

                            @if($isGuestCheckout)
                                @include('web-views.seafood.partials._checkout-guest-account')
                            @endif
                        @endif

                        @include('web-views.seafood.partials._checkout-payment-methods')
                    </div>

                    @include('web-views.seafood.partials._order-summary', ['summaryStep' => 'checkout'])
                </div>
            </section>
        </main>

        @include('web-views.seafood.partials._footer')

    </div>

    <span id="system-country-restrict-status" data-value="{{ $country_restrict_status }}"></span>
@endsection

@push('script')
    @include('web-views.seafood.partials._scripts')

    @include('web-views.seafood.partials._checkout-scripts')
    @php($pixelCartItems = \App\Utils\CartManager::getCartListQuery(type: 'checked'))
    @include('web-views.seafood.partials._meta-pixel-event', ['pixelEvent' => 'InitiateCheckout', 'pixelData' => [
        'content_type' => 'product',
        'content_ids' => $pixelCartItems->pluck('product_id')->unique()->map(fn ($productId) => (string) $productId)->values()->all(),
        'num_items' => (int) $pixelCartItems->sum('quantity'),
        'value' => round((float) $pixelCartItems->sum(fn ($cartItem) => ($cartItem['price'] - $cartItem['discount']) * $cartItem['quantity']), 2),
        'currency' => app(\App\Services\MetaPixelService::class)->getCurrencyCode(),
    ]])

    <script>
        "use strict";

        const deliveryRestrictedCountries = @json($countriesName);
        const seafoodDefaultLocation = {
            lat: {{ (float) $default_location['lat'] }},
            lng: {{ (float) $default_location['lng'] }},
        };
        const seafoodLocationMessages = {
            unavailable: @json(translate('we_could_not_get_your_location_tap_the_map_instead')),
            blocked: @json(translate('location_access_is_blocked_allow_it_from_your_browser_settings_or_tap_your_place_on_the_map')),
            waiting: @json(translate('allow_location_access_in_the_message_shown_by_your_browser_or_tap_your_place_on_the_map')),
            saved: @json(translate('your_location_was_added_to_the_order')),
            outsideEgypt: @json(translate('your_current_location_is_outside_egypt_pick_the_delivery_place_on_the_map')),
        };

        /* Mirrors isDeliveryLocationInEgypt() on the server: the store delivers inside Egypt only. */
        function isSeafoodLocationInEgypt(latitude, longitude) {
            const lat = parseFloat(latitude);
            const lng = parseFloat(longitude);
            return lat >= 21.7 && lat <= 31.9 && lng >= 24.6 && lng <= 37.1;
        }

        function hasSeafoodDeliveryLocation() {
            const fields = seafoodAddressFields.shipping;
            return isSeafoodLocationInEgypt($(fields.latitude).val(), $(fields.longitude).val());
        }

        /* Field ids per form: they mirror the names SystemController reads. */
        const seafoodAddressFields = {
            shipping: {
                form: '#address-form', name: '#name', phone: '#phone', email: '#email', type: '#address_type',
                city: '#city', zip: '#zip, #select2-zip-container', address: '#address', floor: '#floor', apartment: '#apartment',
                latitude: '#latitude', longitude: '#longitude',
            },
            billing: {
                form: '#billing-address-form', name: '#billing_contact_person_name', phone: '#billing_phone', email: '#billing_contact_email',
                type: '#billing_address_type', city: '#billing_city', zip: '#billing_zip',
                address: '#billing_address', latitude: '#billing_latitude', longitude: '#billing_longitude',
            },
        };

        /* Set once the shipping map is ready; lets a chosen saved address move the pin. */
        let seafoodShippingLocationSetter = null;

        function showSeafoodPickedLocation(addressText) {
            const label = $('.sf-location-picked-text');
            label.text(addressText || label.data('empty-text'));
            $('#sf-location-picker').toggleClass('has-location', Boolean(addressText)).removeClass('is-invalid');
        }

        function applySeafoodAddressChoice(choice) {
            const fields = seafoodAddressFields[choice.data('address-kind')];
            const form = $(fields.form);
            const address = choice.data('address') || null;
            const saveToggle = form.find('.sf-address-save');

            $(fields.name).val(address?.contact_person_name ?? '');
            $(fields.phone).val(address?.phone ?? '');
            $(fields.email).val(address?.email ?? '');
            $(fields.type).val(address?.address_type ?? 'home');
            $(fields.city).val(address?.city ?? '');
            $(fields.zip).val(address?.zip ?? '');
            $(fields.address).val(address?.address ?? '');
            if (fields.floor) {
                $(fields.floor).val(address?.floor ?? '');
                $(fields.apartment).val(address?.apartment ?? '');
            }
            // A saved address without a real location (old ones kept the default point) must be located again.
            const hasSavedLocation = isSeafoodLocationInEgypt(address?.latitude, address?.longitude);
            $(fields.latitude).val(hasSavedLocation ? address.latitude : '');
            $(fields.longitude).val(hasSavedLocation ? address.longitude : '');
            if (choice.data('address-kind') === 'shipping') {
                showSeafoodPickedLocation(address?.address ?? '');
                if (hasSavedLocation && seafoodShippingLocationSetter) {
                    seafoodShippingLocationSetter({lat: parseFloat(address.latitude), lng: parseFloat(address.longitude)}, {keepAddress: true});
                }
            }
            form.find('.sf-address-method-id').val(address?.id ?? 0);
            form.find('.is-invalid').removeClass('is-invalid');

            // A new address is saved to the address book by default; a chosen saved address is only updated on request.
            saveToggle.prop('checked', !address)
                .attr('name', address ? saveToggle.data('update-name') : saveToggle.data('save-name'));
            form.find('.sf-address-save-label').text(address ? saveToggle.data('update-label') : saveToggle.data('save-label'));
            if (choice.data('address-kind') === 'shipping') {
                updateSeafoodDeliveryPrice();
            }
        }

        $(document).on('change', '.sf-address-choice', function () {
            applySeafoodAddressChoice($(this));
        });

        $('.sf-address-choice:checked').each(function () {
            applySeafoodAddressChoice($(this));
        });

        $(document).on('change', '#is_check_create_account', function () {
            $('.sf-guest-password-group').prop('hidden', !this.checked);
        });

        $(document).on('keydown', '#address-form input, #billing-address-form input', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });

        function deliveryRestrictedCountriesCheck(countryName, areaSelector, addressSelector) {
            const isDeliverable = deliveryRestrictedCountries.some((country) => country.toLowerCase() === String(countryName).toLowerCase());
            $(areaSelector).toggleClass('map-area-alert-danger', !isDeliverable);
            $(areaSelector).find('.map-address-alert').toggleClass('is-visible', !isDeliverable);
            if (!isDeliverable) {
                $(addressSelector).val('');
                showSeafoodPickedLocation('');
            }
        }

        function findAddressComponent(addressComponents, type) {
            return (addressComponents || []).find((component) => component.types.includes(type)) || {long_name: ''};
        }

        async function initSeafoodShippingMap() {
            const canvas = document.getElementById('location_map_canvas');
            if (!canvas) {
                return;
            }
            const fields = seafoodAddressFields.shipping;
            const map = new google.maps.Map(canvas, {
                center: seafoodDefaultLocation, zoom: 13,
                streetViewControl: false, mapTypeControl: false, fullscreenControl: false, clickableIcons: false, gestureHandling: 'greedy',
            });
            // A classic draggable pin: Advanced Markers need a Map ID and stay invisible without one.
            const marker = new google.maps.Marker({position: seafoodDefaultLocation, map: map, draggable: true});
            const geocoder = new google.maps.Geocoder();

            // A rejected key or project shows Google's error dialog over an unusable map.
            new MutationObserver(function (mutations, observer) {
                if (canvas.querySelector('.gm-err-container, .dismissButton')) {
                    observer.disconnect();
                    switchSeafoodToTypedAddress();
                }
            }).observe(canvas, {childList: true, subtree: true});

            function setDeliveryLocation(coordinates, options = {}) {
                marker.setPosition(coordinates);
                map.panTo(coordinates);
                if (options.zoom) {
                    map.setZoom(options.zoom);
                }
                $(fields.latitude).val(coordinates.lat);
                $(fields.longitude).val(coordinates.lng);
                // A typed address stays as typed; the pin only adds coordinates for the driver.
                if (options.keepAddress || $('#sf-location-picker').hasClass('is-typing')) {
                    return;
                }

                // The coordinates are a usable address until the geocoder answers.
                const coordinatesText = coordinates.lat.toFixed(6) + ', ' + coordinates.lng.toFixed(6);
                $(fields.address).val(coordinatesText);
                showSeafoodPickedLocation(coordinatesText);
                updateSeafoodDeliveryPrice();

                geocoder.geocode({location: coordinates}, function (results, status) {
                    if (status !== google.maps.GeocoderStatus.OK || !results[0]) {
                        return;
                    }
                    const components = results[0].address_components;
                    $(fields.address).val(results[0].formatted_address);
                    $(fields.city).val(findAddressComponent(components, 'locality').long_name || findAddressComponent(components, 'administrative_area_level_1').long_name);
                    showSeafoodPickedLocation(results[0].formatted_address);
                    updateSeafoodDeliveryPrice();
                    if ($('#system-country-restrict-status').data('value')) {
                        deliveryRestrictedCountriesCheck(findAddressComponent(components, 'country').long_name, '.location-map-canvas-area', fields.address);
                    }
                });
            }

            seafoodShippingLocationSetter = setDeliveryLocation;

            map.addListener('click', (mapsMouseEvent) => setDeliveryLocation(mapsMouseEvent.latLng.toJSON()));
            marker.addListener('dragend', () => setDeliveryLocation(marker.getPosition().toJSON()));

            const searchBox = new google.maps.places.SearchBox(document.getElementById('pac-input'));
            map.addListener('bounds_changed', () => searchBox.setBounds(map.getBounds()));
            searchBox.addListener('places_changed', () => {
                const place = searchBox.getPlaces().find((candidate) => candidate.geometry && candidate.geometry.location);
                if (place) {
                    setDeliveryLocation(place.geometry.location.toJSON(), {zoom: 17});
                }
            });

            if (seafoodPendingDeviceLocation) {
                setDeliveryLocation(seafoodPendingDeviceLocation, {zoom: 17});
            } else if ($(fields.address).val() && hasSeafoodDeliveryLocation()) {
                setDeliveryLocation({lat: parseFloat($(fields.latitude).val()), lng: parseFloat($(fields.longitude).val())}, {keepAddress: true, zoom: 16});
            }
        }

        /* The device location works with or without the map: it waits for the map when needed. */
        let seafoodPendingDeviceLocation = null;

        function applySeafoodDeviceLocation(coordinates) {
            showSeafoodLocationHint('');
            // Desktop browsers guess the place from the internet connection, which can land in another country.
            if (!isSeafoodLocationInEgypt(coordinates.lat, coordinates.lng)) {
                toastr.warning(seafoodLocationMessages.outsideEgypt);
                return;
            }
            if ($('#sf-location-picker').hasClass('is-typing')) {
                // The map is hidden while typing, so nothing else shows that the location was saved.
                toastr.success(seafoodLocationMessages.saved);
            }
            if (seafoodShippingLocationSetter) {
                seafoodShippingLocationSetter(coordinates, {zoom: 17});
                return;
            }
            seafoodPendingDeviceLocation = coordinates;
            const fields = seafoodAddressFields.shipping;
            const coordinatesText = coordinates.lat.toFixed(6) + ', ' + coordinates.lng.toFixed(6);
            $(fields.latitude).val(coordinates.lat);
            $(fields.longitude).val(coordinates.lng);
            if (!$('#sf-location-picker').hasClass('is-typing')) {
                $(fields.address).val(coordinatesText);
                showSeafoodPickedLocation(coordinatesText);
            }
            updateSeafoodDeliveryPrice();
        }

        function showSeafoodLocationHint(message) {
            $('.sf-location-blocked').text(message || '').prop('hidden', !message);
        }

        /* An exact fix can fail indoors or on a computer without GPS, where an approximate one still works. */
        function requestSeafoodDevicePosition(onSuccess, onError) {
            navigator.geolocation.getCurrentPosition(onSuccess, function (error) {
                if (error.code === error.PERMISSION_DENIED) {
                    onError(error);
                    return;
                }
                navigator.geolocation.getCurrentPosition(onSuccess, onError, {enableHighAccuracy: false, timeout: 10000, maximumAge: 300000});
            }, {enableHighAccuracy: true, timeout: 10000, maximumAge: 60000});
        }

        function locateSeafoodCustomer(isUserRequest) {
            if (!navigator.geolocation || !$('#sf-location-picker').length) {
                if (isUserRequest) {
                    toastr.warning(seafoodLocationMessages.unavailable);
                }
                return;
            }

            // The browser stays silent until its permission question is answered, so the button must never wait disabled for it.
            const button = $('.sf-use-my-location');
            let permissionHintTimer = null;
            if (isUserRequest) {
                button.addClass('is-loading');
                permissionHintTimer = setTimeout(async function () {
                    const permission = await navigator.permissions?.query({name: 'geolocation'}).catch(() => null);
                    if (button.hasClass('is-loading') && permission?.state !== 'granted') {
                        showSeafoodLocationHint(seafoodLocationMessages.waiting);
                    }
                }, 3000);
            }
            const finishRequest = function () {
                clearTimeout(permissionHintTimer);
                if (isUserRequest) {
                    button.removeClass('is-loading');
                }
            };

            requestSeafoodDevicePosition(function (position) {
                finishRequest();
                // A late automatic answer must not move a place the customer already picked.
                if (isUserRequest || !hasSeafoodDeliveryLocation()) {
                    applySeafoodDeviceLocation({lat: position.coords.latitude, lng: position.coords.longitude});
                }
            }, function (error) {
                finishRequest();
                const isBlocked = error.code === error.PERMISSION_DENIED;
                showSeafoodLocationHint(isBlocked ? seafoodLocationMessages.blocked : '');
                if (isUserRequest) {
                    toastr.warning(isBlocked ? seafoodLocationMessages.blocked : seafoodLocationMessages.unavailable);
                }
            });
        }

        $(document).on('click', '.sf-use-my-location', () => locateSeafoodCustomer(true));

        if (!hasSeafoodDeliveryLocation()) {
            locateSeafoodCustomer(false);
        }

        /* Typing the address replaces the map: by choice, or because the map could not load. */
        function switchSeafoodToTypedAddress() {
            const picker = $('#sf-location-picker');
            if (!picker.length || picker.hasClass('is-typing')) {
                return;
            }
            picker.addClass('is-typing').removeClass('has-location');
            // The current-location button stays: a typed address still needs the customer's location.
            picker.find('.sf-map-canvas, .sf-map-search, .sf-location-picked, .sf-type-address-instead').prop('hidden', true);
            const typedAddress = picker.find('.sf-typed-address').prop('hidden', false);
            typedAddress.val('');
            $(seafoodAddressFields.shipping.address).val('');
        }

        $(document).on('click', '.sf-type-address-instead', function () {
            switchSeafoodToTypedAddress();
            $('.sf-typed-address').trigger('focus');
        });

        $(document).on('change', '.sf-typed-address', updateSeafoodDeliveryPrice);

        $(document).on('input', '.sf-typed-address', function () {
            $(seafoodAddressFields.shipping.address).val(this.value.trim());
            $('#sf-location-picker').removeClass('is-invalid');
        });

        /* Google calls this when the API key is rejected. */
        window.gm_authFailure = switchSeafoodToTypedAddress;

        function mapsShopping() {
            initSeafoodShippingMap().catch(switchSeafoodToTypedAddress);
        }
    </script>

    @if(getWebConfig('map_api_status') == 1)
        <script src="https://maps.googleapis.com/maps/api/js?key={{ getWebConfig('map_api_key') }}&callback=mapsShopping&loading=async&libraries=places"
                onerror="switchSeafoodToTypedAddress()" defer></script>
    @endif
@endpush
