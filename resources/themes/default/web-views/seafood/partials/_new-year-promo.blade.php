{{-- Takes the place of the app coupon section while the New Year free delivery offer runs. --}}
@php($newYearSaving = $newYearOffer['saved_amount'].' '.$appPromoOffer['currency_symbol'])
<section id="app" class="sf-gutter sf-app-promo-section" aria-labelledby="sf-app-promo-title">
    <div class="sf-app-promo sf-ny-promo">
        <span class="sf-ny-lights" aria-hidden="true"></span>
        <svg class="sf-ny-fireworks" viewBox="0 0 340 170" aria-hidden="true">
            <g stroke="#F2A43A"><path d="M102.0 92.0L130.0 92.0M99.6 101.0L123.8 115.0M93.0 107.6L107.0 131.8M84.0 110.0L84.0 138.0M75.0 107.6L61.0 131.8M68.4 101.0L44.2 115.0M66.0 92.0L38.0 92.0M68.4 83.0L44.2 69.0M75.0 76.4L61.0 52.2M84.0 74.0L84.0 46.0M93.0 76.4L107.0 52.2M99.6 83.0L123.8 69.0"></path></g>
            <g stroke="#F47A45"><path d="M233.6 62.0L266.9 68.7M229.9 70.1L257.0 90.6M223.1 75.8L238.6 106.1M214.5 78.0L215.3 112.0M205.8 76.2L191.8 107.2M198.7 70.8L172.6 92.7M194.6 62.9L161.7 71.3M194.4 54.0L161.1 47.3M198.1 45.9L171.0 25.4M204.9 40.2L189.4 9.9M213.5 38.0L212.7 4.0M222.2 39.8L236.2 8.8M229.3 45.2L255.4 23.3M233.4 53.1L266.3 44.7"></path></g>
            <g stroke="#7CC4E4"><path d="M314.0 122.0L332.0 122.0M312.1 127.9L326.7 138.5M307.1 131.5L312.7 148.6M300.9 131.5L295.3 148.6M295.9 127.9L281.3 138.5M294.0 122.0L276.0 122.0M295.9 116.1L281.3 105.5M300.9 112.5L295.3 95.4M307.1 112.5L312.7 95.4M312.1 116.1L326.7 105.5"></path></g>
        </svg>

        <div class="sf-app-promo-copy">
            <span class="sf-app-promo-eyebrow">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="2" width="12" height="20" rx="3"></rect><path d="M11 18h2"></path></svg>
                {{ translate('new_year_offer_from_the_app_only') }}
            </span>
            <h2 class="sf-app-promo-title" id="sf-app-promo-title">{{ str_replace('{year}', $newYearOffer['year'], translate('the_zero_in_this_year_is_your_delivery_price')) }}</h2>
            <p class="sf-app-promo-text">{{ translate('order_from_the_app_and_delivery_in_cairo_and_giza_is_on_us') }}
                <strong>{{ str_replace('{amount}', $newYearSaving, translate('you_save_this_amount_of_delivery_on_every_order')) }}</strong></p>
            <ul class="sf-ny-facts">
                <li class="is-zone">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21s-6.5-5.6-6.5-10a6.5 6.5 0 0 1 13 0c0 4.4-6.5 10-6.5 10Z"></path><circle cx="12" cy="11" r="2.4"></circle></svg>
                    {{ translate('for_cairo_and_giza') }}
                </li>
                <li>{{ translate('without_a_code') }}</li>
                <li>{{ translate('until') }} <bdi>{{ $newYearOffer['end_date'] }}</bdi></li>
            </ul>

            @include('web-views.seafood.partials._store-badges', ['googlePlayUrl' => $googlePlayUrl, 'appStoreUrl' => $appStoreUrl, 'showComingSoon' => true])
        </div>

        <div class="sf-app-promo-visual sf-ny-visual" aria-hidden="true">
            <div class="sf-ny-scene">
                <span class="sf-ny-save">{{ translate('you_save_this_much') }} <bdi>{{ $newYearSaving }}</bdi></span>
                @include('web-views.seafood.partials._new-year-number', ['buoyLabel' => $appPromoOffer['currency_symbol']])
            </div>
        </div>

        <svg class="sf-ny-wave" viewBox="0 0 2400 120" preserveAspectRatio="none" aria-hidden="true">
            <path d="M0 40c100-36 200-36 300 0s200 36 300 0 200-36 300 0 200 36 300 0 200-36 300 0 200 36 300 0 200-36 300 0 200 36 300 0v80H0Z"></path>
        </svg>
        <svg class="sf-ny-wave is-front" viewBox="0 0 2400 120" preserveAspectRatio="none" aria-hidden="true">
            <path d="M0 40c100 36 200 36 300 0s200-36 300 0 200 36 300 0 200-36 300 0 200 36 300 0 200-36 300 0 200 36 300 0 200-36 300 0v80H0Z"></path>
        </svg>
    </div>
</section>
