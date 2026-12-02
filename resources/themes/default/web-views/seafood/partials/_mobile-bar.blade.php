@php($cartItemsCount = $cartItemsCount ?? \App\Utils\CartManager::getCartListQuery()->count())

        <div class="sf-mobile-bar">
            @include('web-views.seafood.partials._mobile-app-offer')

            <a href="{{ $web_config['guest_checkout_status'] || auth('customer')->check() ? route('shop-cart') : route('customer.auth.login') }}"
               class="sf-mobile-cart" aria-label="{{ translate('view_cart') }}" title="{{ translate('view_cart') }}">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h2l2.2 10.2a2 2 0 0 0 2 1.6h6.9a2 2 0 0 0 2-1.5L21 8H7"></path><circle cx="10" cy="20" r="1.4"></circle><circle cx="18" cy="20" r="1.4"></circle></svg>
                <span class="sf-mobile-cart-count seafood-cart-count">{{ $cartItemsCount }}</span>
            </a>
        </div>
        <div class="sf-mobile-bar-spacer"></div>
