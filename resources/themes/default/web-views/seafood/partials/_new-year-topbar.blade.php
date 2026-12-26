@php($topbarGoogleStore = getWebConfig(name: 'download_app_google_store') ?? [])
@php($topbarAppleStore = getWebConfig(name: 'download_app_apple_store') ?? [])

<div class="sf-ny-topbar">
    <div class="sf-gutter sf-ny-topbar-inner">
        @include('web-views.seafood.partials._new-year-number')
        <span class="sf-ny-topbar-text">
            <strong><span class="sf-ny-topbar-wish">{{ translate('happy_new_year') }}</span> {{ translate('free_delivery_from_the_app') }}</strong>
            <span><b>{{ translate('you_save_this_much') }} <bdi>{{ $newYearOffer['saved_amount'] }} {{ getCurrencySymbol(currencyCode: getCurrencyCode(type: 'web'), type: 'web') }}</bdi></b> {{ translate('for_cairo_and_giza') }}<span class="sf-ny-topbar-date"> · {{ translate('until') }} <bdi>{{ $newYearOffer['end_date'] }}</bdi></span></span>
        </span>
        <a href="{{ $whatsappLink }}" target="_blank" rel="noopener" class="sf-topbar-info sf-ny-topbar-whatsapp">{{ translate('order_via_whatsapp') }}</a>
        <a href="{{ route('home') }}#app" class="sf-ny-topbar-cta"
           data-google-play-url="{{ !empty($topbarGoogleStore['status']) ? ($topbarGoogleStore['link'] ?? '') : '' }}"
           data-app-store-url="{{ !empty($topbarAppleStore['status']) ? ($topbarAppleStore['link'] ?? '') : '' }}">{{ translate('download_the_app') }}</a>
    </div>
</div>
