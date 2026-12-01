@php
    $isLuckyWheelPopupPage = isset(VIEW_FILE_NAMES['lucky_wheel']) && auth('customer')->check()
        && !Request::routeIs('lucky-wheel', 'checkout-complete', 'checkout-complete-wallet', 'order-placed', 'order-placed-success');
    // Checkout pages show it only when the customer is leaving, never on top of the form.
    $isLuckyWheelCheckoutPage = Request::routeIs('checkout-details', 'checkout-payment', 'checkout-review');
    $luckyWheelService = $isLuckyWheelPopupPage ? app(\App\Services\LuckyWheelService::class) : null;
    $canSpinLuckyWheel = $luckyWheelService && $luckyWheelService->isEnabled()
        && $luckyWheelService->getCustomerStatus(customerId: auth('customer')->id())['can_spin'];
@endphp

@if($canSpinLuckyWheel)
    <div class="sf-lw-popup" id="sf-lw-popup" role="dialog" aria-modal="true" aria-labelledby="sf-lw-popup-title" hidden
         data-dismiss-key="sf-lucky-wheel-popup:{{ auth('customer')->id() }}:{{ $luckyWheelService->getBusinessNow()->toDateString() }}"
         data-auto-open="{{ $isLuckyWheelCheckoutPage ? 0 : 1 }}">
        <div class="sf-lw-popup-dialog">
            <button type="button" class="sf-lw-popup-close" data-lw-popup-close aria-label="{{ translate('close') }}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="m6 6 12 12M18 6 6 18"></path></svg>
            </button>
            <span class="sf-lw-popup-icon" aria-hidden="true">
                <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="8.4"></circle><path d="M12 3.6v16.8M3.6 12h16.8M6.1 6.1l11.8 11.8M17.9 6.1 6.1 17.9"></path><circle cx="12" cy="12" r="2" fill="currentColor"></circle></svg>
            </span>
            <h2 class="sf-lw-popup-title" id="sf-lw-popup-title">{{ translate('try_your_luck_today') }}</h2>
            <p class="sf-lw-popup-text">{{ translate('spin_the_lucky_wheel_for_a_chance_to_win_a_free_gift_with_your_next_order') }}</p>
            <div class="sf-lw-popup-actions">
                <a href="{{ route('lucky-wheel') }}" class="sf-lw-popup-cta" data-lw-popup-go>{{ translate('spin_the_wheel') }}</a>
                <button type="button" class="sf-lw-popup-later" data-lw-popup-close>{{ translate('maybe_later') }}</button>
            </div>
        </div>
    </div>

    <style>
        .sf-lw-popup { position: fixed; inset: 0; z-index: 1060; display: flex; align-items: center; justify-content: center; padding: 16px; background: rgba(var(--sh-navy-rgb), .55); }
        .sf-lw-popup[hidden] { display: none; }
        .sf-lw-popup-dialog { position: relative; width: 100%; max-width: 400px; background: #FFFFFF; border-radius: 24px; padding: 34px 24px 24px; text-align: center; box-shadow: 0 30px 60px -30px rgba(var(--sh-navy-rgb), .9); }
        .sf-lw-popup-close { position: absolute; top: 12px; inset-inline-end: 12px; width: 40px; height: 40px; border: none; border-radius: 12px; background: var(--sh-mist); color: var(--sh-navy); display: grid; place-items: center; cursor: pointer; }
        .sf-lw-popup-icon { width: 84px; height: 84px; margin: 0 auto 14px; border-radius: 50%; background: var(--sh-sea-50); color: var(--sh-sea-700); display: grid; place-items: center; animation: pulseRing 2s infinite; }
        .sf-lw-popup-title { font-family: var(--sh-font-display); font-size: 21px; font-weight: 800; color: var(--sh-navy); margin: 0 0 8px; overflow-wrap: anywhere; }
        .sf-lw-popup-text { font-size: 15px; line-height: 1.8; color: var(--sh-muted); margin: 0 0 20px; overflow-wrap: anywhere; }
        .sf-lw-popup-actions { display: flex; flex-direction: column; gap: 10px; }
        .sf-lw-popup-cta { display: flex; align-items: center; justify-content: center; min-height: 50px; border-radius: 14px; background: var(--sh-sea); color: #FFFFFF; font-family: var(--sh-font-display); font-size: 16px; font-weight: 700; }
        .sf-lw-popup-cta:hover { background: var(--sh-sea-700); color: #FFFFFF; }
        .sf-lw-popup-later { min-height: 44px; border: none; background: none; color: var(--sh-muted); font-family: var(--sh-font-display); font-size: 14.5px; font-weight: 600; cursor: pointer; }
        @media (prefers-reduced-motion: reduce) { .sf-lw-popup-icon { animation: none; } }
    </style>

    <script>
        'use strict';
        (function () {
            const popup = document.getElementById('sf-lw-popup');
            const dismissKey = popup.dataset.dismissKey;
            {{-- Shown at most once a day on arrival and once a day when leaving; spinning stops both. --}}
            const exitKey = dismissKey + ':exit';
            const isRemembered = (key) => { try { return window.localStorage.getItem(key) === '1'; } catch (error) { return false; } };
            const remember = (key) => { try { window.localStorage.setItem(key, '1'); } catch (error) {} };
            let leaveAfterClose = false;

            const openPopup = () => { popup.hidden = false; document.body.style.overflow = 'hidden'; };
            const closePopup = () => {
                remember(dismissKey);
                popup.hidden = true;
                document.body.style.overflow = '';
                if (leaveAfterClose) {
                    leaveAfterClose = false;
                    history.back();
                }
            };
            const openOnExit = () => {
                if (!popup.hidden || isRemembered(exitKey)) {
                    return false;
                }
                remember(exitKey);
                openPopup();
                return true;
            };

            popup.querySelectorAll('[data-lw-popup-close]').forEach((button) => button.addEventListener('click', closePopup));
            popup.querySelector('[data-lw-popup-go]').addEventListener('click', () => { remember(dismissKey); remember(exitKey); });
            popup.addEventListener('click', (event) => { if (event.target === popup) { closePopup(); } });
            document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !popup.hidden) { closePopup(); } });

            if (popup.dataset.autoOpen === '1' && !isRemembered(dismissKey)) {
                setTimeout(() => { if (popup.hidden) { openPopup(); } }, 1200);
            }

            if (isRemembered(exitKey)) {
                return;
            }
            {{-- Desktop: the pointer leaves through the top of the window, toward the tabs or the close button. --}}
            document.addEventListener('mouseout', (event) => {
                if (!event.relatedTarget && event.clientY <= 0) {
                    openOnExit();
                }
            });
            {{-- Phones: the first back press opens the popup instead of leaving; closing it then goes back. --}}
            if (window.matchMedia('(hover: none)').matches && window.history.pushState) {
                history.replaceState(Object.assign({}, history.state, { sfLuckyWheelExitBase: true }), '');
                history.pushState({ sfLuckyWheelExitGuard: true }, '');
                window.addEventListener('popstate', (event) => {
                    if (event.state && event.state.sfLuckyWheelExitBase && openOnExit()) {
                        leaveAfterClose = true;
                    }
                });
            }
        })();
    </script>
@endif
