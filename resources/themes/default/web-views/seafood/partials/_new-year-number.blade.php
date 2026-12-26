{{-- The new year with its zero drawn as the lifebuoy: the zero is the delivery price. --}}
@php([$yearBeforeZero, $yearAfterZero] = explode('0', (string) $newYearOffer['year'], 2))
<span class="sf-ny-number" dir="ltr" aria-hidden="true"><span>{{ $yearBeforeZero }}</span>@include('web-views.seafood.partials._new-year-buoy')<span>{{ $yearAfterZero }}</span></span>
