@php
    $mobileFirstOrderGiftService = app(\App\Services\MobileFirstOrderGiftService::class);
    $isFirstOrderGiftOffered = $mobileFirstOrderGiftService->isEnabled()
        && $mobileFirstOrderGiftService->isPhoneVisitor(request: request())
        && !(auth('customer')->check() && $mobileFirstOrderGiftService->hasCustomerOrdered(customerId: auth('customer')->id()));
    // Cart and checkout: when the customer leaves with items in the cart, ask them to finish the order instead.
    $isOrderPage = Request::routeIs('shop-cart', 'checkout-details', 'checkout-payment', 'checkout-review');
    $showGiftPopup = $isOrderPage
        ? \App\Utils\CartManager::getCartListQuery()->count() > 0
        : $isFirstOrderGiftOffered && !Request::routeIs('lucky-wheel', 'checkout-complete', 'checkout-complete-wallet', 'order-placed', 'order-placed-success');
@endphp

@if($showGiftPopup)
    <div class="sf-gift-popup" id="sf-gift-popup" role="dialog" aria-modal="true" aria-labelledby="sf-gift-popup-title" hidden
         data-dismiss-key="sf-mobile-first-order-gift:{{ now()->toDateString() }}"
         data-order-page="{{ $isOrderPage ? 1 : 0 }}">
        <div class="sf-gift-popup-dialog">
            <button type="button" class="sf-gift-popup-close" data-gift-popup-close aria-label="{{ translate('close') }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="m6 6 12 12M18 6 6 18"></path></svg>
            </button>
            <span class="sf-gift-popup-icon" aria-hidden="true">
                <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="8" width="17" height="4" rx="1"></rect><path d="M5 12v8h14v-8M12 8v12M12 8S10.5 3.5 8 4.5 9.5 8 12 8Zm0 0s1.5-4.5 4-3.5S14.5 8 12 8Z"></path></svg>
            </span>
            @if($isOrderPage)
                <h2 class="sf-gift-popup-title" id="sf-gift-popup-title">{{ translate('wait_your_order_is_not_complete_yet') }}</h2>
                <p class="sf-gift-popup-text">{{ $isFirstOrderGiftOffered ? translate('complete_your_order_now_and_get_a_free_salmon_pack_50g') : translate('one_step_left_and_your_order_is_on_its_way') }}</p>
                <div class="sf-gift-popup-actions">
                    <button type="button" class="sf-gift-popup-cta" data-gift-popup-stay>{{ translate('complete_the_order') }}</button>
                    <button type="button" class="sf-gift-popup-later" data-gift-popup-close>{{ translate('no_thanks') }}</button>
                </div>
            @else
                <h2 class="sf-gift-popup-title" id="sf-gift-popup-title">{{ translate('a_gift_with_your_first_order') }}</h2>
                <p class="sf-gift-popup-text">{{ translate('order_now_and_win_a_free_salmon_pack_50g') }}</p>
                <div class="sf-gift-popup-actions">
                    <button type="button" class="sf-gift-popup-cta" data-gift-popup-stay>{{ translate('shop_now') }}</button>
                </div>
            @endif
        </div>
    </div>

    <style>
        .sf-gift-popup { position: fixed; inset: 0; z-index: 1060; display: flex; align-items: center; justify-content: center; padding: 16px; background: rgba(var(--sh-navy-rgb), .55); }
        .sf-gift-popup[hidden] { display: none; }
        .sf-gift-popup-dialog { position: relative; width: 100%; max-width: 400px; background: #FFFFFF; border-radius: 24px; padding: 34px 24px 24px; text-align: center; box-shadow: 0 30px 60px -30px rgba(var(--sh-navy-rgb), .9); }
        .sf-gift-popup-close { position: absolute; top: 12px; inset-inline-end: 12px; width: 40px; height: 40px; border: none; border-radius: 12px; background: var(--sh-mist); color: var(--sh-navy); display: grid; place-items: center; cursor: pointer; }
        .sf-gift-popup-icon { width: 84px; height: 84px; margin: 0 auto 14px; border-radius: 50%; background: var(--sh-sea-50); color: var(--sh-sea-700); display: grid; place-items: center; }
        .sf-gift-popup-title { font-family: var(--sh-font-display); font-size: 21px; font-weight: 800; color: var(--sh-navy); margin: 0 0 8px; overflow-wrap: anywhere; }
        .sf-gift-popup-text { font-size: 15px; line-height: 1.8; color: var(--sh-muted); margin: 0 0 20px; overflow-wrap: anywhere; }
        .sf-gift-popup-text strong { color: var(--sh-navy); }
        .sf-gift-popup-cta { width: 100%; min-height: 50px; border: none; border-radius: 14px; background: var(--sh-sea); color: #FFFFFF; font-family: var(--sh-font-display); font-size: 16px; font-weight: 700; cursor: pointer; }
        .sf-gift-popup-cta:hover { background: var(--sh-sea-700); }
        .sf-gift-popup-actions { display: flex; flex-direction: column; gap: 10px; }
        .sf-gift-popup-later { min-height: 44px; border: none; background: none; color: var(--sh-muted); font-family: var(--sh-font-display); font-size: 14.5px; font-weight: 600; cursor: pointer; }
    </style>

    <script>
        'use strict';
        (function () {
            const popup = document.getElementById('sf-gift-popup');
            const dismissKey = popup.dataset.dismissKey;
            const isOrderPage = popup.dataset.orderPage === '1';
            {{-- The lucky wheel offer comes first for customers who can spin; one popup at a time (it never shows on order pages). --}}
            if (document.getElementById('sf-lw-popup')) {
                return;
            }
            {{-- Opens once a day on arrival (not on cart or checkout) and on every page the customer leaves. --}}
            const isRemembered = () => { try { return window.localStorage.getItem(dismissKey) === '1'; } catch (error) { return false; } };

            {{-- Never on top of the screen shown right after an order. --}}
            const openPopup = () => {
                if (!popup.hidden || document.getElementById('sf-order-app-screen')) {
                    return false;
                }
                popup.hidden = false;
                document.body.style.overflow = 'hidden';
                return true;
            };
            const exitIntent = window.seafoodOnExitIntent(openPopup, { isCheckoutPage: isOrderPage });
            const closePopup = (isStaying = false) => {
                try { window.localStorage.setItem(dismissKey, '1'); } catch (error) {}
                popup.hidden = true;
                document.body.style.overflow = '';
                exitIntent.afterClose({ isStaying: isStaying });
            };
            popup.querySelectorAll('[data-gift-popup-close]').forEach((button) => button.addEventListener('click', () => closePopup()));
            {{-- "Shop now" / "Complete the order" keep the customer here, even when the popup opened because they were leaving. --}}
            popup.querySelector('[data-gift-popup-stay]').addEventListener('click', () => closePopup(true));
            popup.addEventListener('click', (event) => { if (event.target === popup) { closePopup(); } });
            document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !popup.hidden) { closePopup(); } });

            if (!isOrderPage && !isRemembered()) {
                setTimeout(openPopup, 1500);
            }
        })();
    </script>
@endif
