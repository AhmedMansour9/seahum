{{-- Shown once right after an order: invites the customer to follow it in the app. Orders placed as a guest join the app account that registers with the same phone. --}}
@php
    $appScreenOrderIds = array_values(array_filter((array) ($orderSuccessIds ?? []), 'is_numeric'));
    $appScreenGoogleStore = getWebConfig(name: 'download_app_google_store') ?? [];
    $appScreenAppleStore = getWebConfig(name: 'download_app_apple_store') ?? [];
    $appScreenGooglePlayUrl = !empty($appScreenGoogleStore['status']) ? ($appScreenGoogleStore['link'] ?? null) : null;
    $appScreenAppStoreUrl = !empty($appScreenAppleStore['status']) ? ($appScreenAppleStore['link'] ?? null) : null;
    $appScreenIsCustomer = auth('customer')->check();
    /* Order ids can come from the URL, so the phone is only read from an order placed by this visitor. */
    $appScreenGuestOrder = !$appScreenIsCustomer && $appScreenOrderIds && session('guest_id')
        ? \App\Models\Order::whereIn('id', $appScreenOrderIds)->where(['is_guest' => 1, 'customer_id' => session('guest_id')])->first()
        : null;
    $appScreenPhone = $appScreenIsCustomer ? (auth('customer')->user()->phone ?: null) : ($appScreenGuestOrder ? getOrderCustomerPhone(order: $appScreenGuestOrder) : null);
    $appScreenHasApp = $appScreenGooglePlayUrl || $appScreenAppStoreUrl;
    $appScreenOrderLabel = '#'.implode(' · #', $appScreenOrderIds);
@endphp

@if($appScreenOrderIds)
    <div class="sf-modal sf-app-track-modal" id="sf-order-app-screen" role="dialog" aria-modal="true" aria-labelledby="sf-app-track-title" hidden>
        <div class="sf-modal-dialog sf-app-track-dialog{{ $appScreenHasApp ? '' : ' is-without-app' }}">
            <button type="button" class="sf-app-track-close" data-sf-modal-close aria-label="{{ translate('close') }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"></path></svg>
            </button>

            @if($appScreenHasApp)
            <div class="sf-app-track-visual" aria-hidden="true">
                <span class="sf-app-track-glow"></span>
                <div class="sf-app-track-phone">
                    <span class="sf-app-track-notch"></span>
                    <div class="sf-app-track-screen">
                        <span class="sf-app-track-screen-label">{{ translate('my_orders_in_the_app') }}</span>
                        <strong class="sf-app-track-screen-order"><bdi dir="ltr">{{ $appScreenOrderLabel }}</bdi></strong>
                        <ol class="sf-app-track-timeline">
                            <li class="is-done"><span class="sf-app-track-dot"></span>{{ translate('order_received') }}</li>
                            <li class="is-current"><span class="sf-app-track-dot"></span>{{ translate('being_prepared_fresh') }}</li>
                            <li><span class="sf-app-track-dot"></span>{{ translate('on_the_way_to_you') }}</li>
                            <li><span class="sf-app-track-dot"></span>{{ translate('delivered') }}</li>
                        </ol>
                    </div>
                </div>
                <span class="sf-app-track-bubble">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"></path><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"></path></svg>
                    {{ translate('your_order_is_being_prepared_now') }}
                </span>
            </div>
            @endif

            <div class="sf-app-track-copy">
                <span class="sf-app-track-badge">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"></path></svg>
                    {{ translate('order_received') }} <bdi dir="ltr">{{ $appScreenOrderLabel }}</bdi>
                </span>

                @if($appScreenHasApp)
                <h2 class="sf-app-track-title" id="sf-app-track-title">{{ translate('follow_your_order_step_by_step_from_the_app') }}</h2>
                <p class="sf-app-track-text">{{ translate('know_when_it_is_prepared_when_it_leaves_with_the_courier_and_when_it_is_close') }}</p>

                <ol class="sf-app-track-steps">
                    <li>
                        <span class="sf-app-track-step-num">1</span>
                        <span>{{ translate('download_the_sea_hum_app') }}</span>
                    </li>
                    <li>
                        <span class="sf-app-track-step-num">2</span>
                        <span>
                            {{ $appScreenIsCustomer ? translate('log_in_with_the_same_phone_number') : translate('sign_up_with_the_same_phone_number_you_ordered_with') }}
                            @if($appScreenPhone)
                                <bdi dir="ltr" class="sf-app-track-phone-chip">{{ $appScreenPhone }}</bdi>
                            @endif
                        </span>
                    </li>
                    <li>
                        <span class="sf-app-track-step-num">3</span>
                        <span>{{ translate('you_will_find_your_order_waiting_in_my_orders') }}</span>
                    </li>
                </ol>

                @include('web-views.seafood.partials._store-badges', ['googlePlayUrl' => $appScreenGooglePlayUrl, 'appStoreUrl' => $appScreenAppStoreUrl])

                @else
                <h2 class="sf-app-track-title" id="sf-app-track-title">{{ translate('thank_you_for_your_purchase') }}</h2>
                <p class="sf-app-track-text">{{ translate('we_have_received_your_order_and_will_ship_it_shortly') }}</p>
                @endif

                <div class="sf-app-track-actions">
                    <a href="{{ $appScreenIsCustomer ? route('account-oder') : route('track-order.index') }}" class="sf-text-link">{{ $appScreenHasApp ? translate('or_track_it_from_the_website') : translate('track_your_order') }}</a>
                    <button type="button" class="sf-app-track-later" data-sf-modal-close>{{ translate('continue_shopping') }}</button>
                </div>
            </div>
        </div>
    </div>

    @push('script')
        <script>
            "use strict";
            $(function () {
                openSeafoodModal('sf-order-app-screen');
            });
        </script>
    @endpush
@endif
