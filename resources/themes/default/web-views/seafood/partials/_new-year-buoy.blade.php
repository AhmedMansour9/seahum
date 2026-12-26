{{-- The zero of the new year: a lifebuoy in a party hat. $buoyLabel is written inside the ring. --}}
<svg class="sf-ny-buoy" viewBox="0 0 124 138" aria-hidden="true">
    <circle cx="58" cy="82" r="40" fill="none" stroke="#FFFDF9" stroke-width="26"></circle>
    <circle cx="58" cy="82" r="40" fill="none" stroke="#F47A45" stroke-width="26" stroke-dasharray="31.42 31.42" transform="rotate(-22 58 82)"></circle>
    <circle cx="58" cy="82" r="52" fill="none" stroke="#082B49" stroke-opacity=".16" stroke-width="2.5"></circle>
    <path d="M27 61a37 37 0 0 1 27-17" fill="none" stroke="#FFFFFF" stroke-opacity=".7" stroke-width="4" stroke-linecap="round"></path>
    @isset($buoyLabel)
        <text x="58" y="88" text-anchor="middle" fill="#FFFFFF" font-size="17" font-weight="800" style="font-family: var(--sh-font-display);">{{ $buoyLabel }}</text>
    @endisset
    <g transform="rotate(24 80 40)">
        <path d="M50 42C54 16 74 2 96 8c10 3 16 10 18 20-9-6-15-5-17 2-2 5-1 9 0 12Z" fill="#D92F45"></path>
        <path d="M62 38c4-13 13-22 26-25" fill="none" stroke="#FFFFFF" stroke-opacity=".28" stroke-width="3" stroke-linecap="round"></path>
        <rect x="44" y="36" width="60" height="14" rx="7" fill="#FFFFFF"></rect>
        <circle cx="114" cy="31" r="8" fill="#FFFFFF"></circle>
    </g>
</svg>
