        /* New Year free delivery offer: replaces the topbar and the app coupon while it runs. */
        .sf-ny-number { display: inline-flex; align-items: flex-end; font-family: 'Segoe UI', Helvetica, Arial, sans-serif; font-weight: 900; line-height: .74; letter-spacing: -.03em; color: #FFFFFF; }
        .sf-ny-buoy { flex-shrink: 0; width: .8em; height: auto; margin: 0 -.03em -.05em .03em; overflow: visible; transform-origin: 46% 60%; animation: sfNyBob 4.5s ease-in-out infinite; }
        @keyframes sfNyBob { 0%, 100% { transform: translateY(0) rotate(-5deg); } 50% { transform: translateY(-.035em) rotate(6deg); } }

        .sf-ny-topbar { background: linear-gradient(90deg, var(--sh-abyss), #0B4569 50%, var(--sh-abyss)); color: var(--sh-sea-100); }
        .sf-ny-topbar-inner { max-width: 1240px; min-height: 54px; margin: 0 auto; padding: 6px 20px; display: flex; align-items: center; gap: 14px; }
        .sf-ny-topbar .sf-ny-number { flex-shrink: 0; font-size: 34px; }
        .sf-ny-topbar-text { flex: 1; min-width: 0; display: flex; flex-wrap: wrap; align-items: baseline; gap: 0 12px; font-size: 13.5px; line-height: 1.55; }
        .sf-ny-topbar-text strong { font-family: var(--sh-font-display); font-size: 15.5px; font-weight: 800; color: #FFFFFF; }
        .sf-ny-topbar-text b { font-weight: 700; color: var(--sh-gold); }
        .sf-ny-topbar-whatsapp { flex-shrink: 0; padding: 8px 4px; color: var(--sh-sea-300); font-size: 13px; font-weight: 700; }
        .sf-ny-topbar-whatsapp:hover { color: #FFFFFF; }
        .sf-ny-topbar-cta { flex-shrink: 0; display: inline-flex; align-items: center; min-height: 38px; padding: 0 16px; border-radius: 999px; background: var(--sh-salmon); color: var(--sh-abyss); font-family: var(--sh-font-display); font-size: 13.5px; font-weight: 800; white-space: nowrap; transition: background .2s; }
        .sf-ny-topbar-cta:hover, .sf-ny-topbar-cta:focus { background: #FFFFFF; color: var(--sh-abyss); }
        .sf-ny-topbar-cta:focus-visible { outline: 2px solid #FFFFFF; outline-offset: 2px; }

        .sf-ny-promo { padding-top: clamp(64px, 6.5vw, 88px); padding-bottom: clamp(84px, 8vw, 112px); background: radial-gradient(circle at 20% 24%, rgba(255,255,255,.55) 0 1px, transparent 1.8px) 0 0 / 190px 150px, radial-gradient(circle at 74% 62%, rgba(255,255,255,.35) 0 1px, transparent 1.8px) 0 0 / 240px 210px, linear-gradient(180deg, var(--sh-abyss) 0%, var(--sh-navy-800) 55%, #0B5C86 100%); }
        .sf-ny-lights, .sf-ny-lights::after { position: absolute; top: 0; inset-inline: 0; height: 52px; background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='180' height='52'%3E%3Cpath d='M0 4Q90 44 180 4' fill='none' stroke='%237CC4E4' stroke-opacity='.45' stroke-width='1.5'/%3E%3Cg%3E%3Ccircle cx='36' cy='23' r='5' fill='%23F2A43A'/%3E%3Ccircle cx='108' cy='29' r='5' fill='%23F47A45'/%3E%3C/g%3E%3C/svg%3E") 0 0 / 180px 52px repeat-x; }
        .sf-ny-lights::after { content: ""; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='180' height='52'%3E%3Ccircle cx='72' cy='29' r='5' fill='%23FFFDF9'/%3E%3Ccircle cx='144' cy='23' r='5' fill='%237CC4E4'/%3E%3C/svg%3E"); animation: sfNyTwinkle 2.8s ease-in-out infinite; }
        @keyframes sfNyTwinkle { 0%, 100% { opacity: 1; } 50% { opacity: .3; } }
        .sf-ny-facts { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 0; margin: 0; padding: 0; list-style: none; font-family: var(--sh-font-display); font-size: 15px; font-weight: 700; color: #FFFFFF; }
        .sf-ny-facts .is-zone { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; border-radius: 999px; background: var(--sh-gold); color: var(--sh-abyss); font-weight: 800; }
        .sf-ny-facts li + li::before { content: ""; display: inline-block; width: 5px; height: 5px; margin-inline: 12px; border-radius: 50%; background: var(--sh-salmon); vertical-align: middle; }
        .sf-ny-promo .sf-store-badge-name { white-space: nowrap; }
        .sf-ny-visual { container-type: inline-size; align-self: end; width: 100%; min-height: 0; margin-bottom: clamp(-62px, -4.2vw, -40px); }
        .sf-ny-visual .sf-ny-number { font-size: min(38cqw, 210px); }
        .sf-ny-promo .sf-app-promo-text strong { color: var(--sh-gold); font-weight: 800; }
        .sf-ny-scene { position: relative; }
        .sf-ny-save { position: absolute; right: 0; bottom: calc(100% + 14px); padding: 6px 16px; border-radius: 12px; background: var(--sh-paper); color: var(--sh-salmon-800); font-family: var(--sh-font-display); font-size: clamp(16px, 5cqw, 22px); font-weight: 900; line-height: 1.5; white-space: nowrap; transform: rotate(4deg); box-shadow: 0 16px 30px -14px rgba(0,0,0,.7); }
        .sf-ny-save::after { content: ""; position: absolute; top: 100%; left: 50%; width: 14px; height: 14px; margin: -8px 0 0 -7px; border-radius: 3px; background: inherit; transform: rotate(45deg); }
        .sf-ny-old-price { opacity: .7; font-weight: 700; }
        .sf-ny-fireworks { position: absolute; z-index: -1; top: 74px; inset-inline-end: clamp(24px, 6vw, 90px); width: clamp(220px, 27vw, 340px); height: auto; fill: none; stroke-width: 3; stroke-linecap: round; }
        .sf-ny-fireworks g { transform-box: fill-box; transform-origin: center; animation: sfNyBurst 4.8s ease-out infinite; }
        .sf-ny-fireworks g + g { animation-delay: 1.6s; }
        .sf-ny-fireworks g + g + g { animation-delay: 3s; }
        @keyframes sfNyBurst { 0% { transform: scale(.35); opacity: 0; } 22% { transform: scale(1); opacity: 1; } 70% { transform: scale(1.04); opacity: .85; } 100% { transform: scale(1.08); opacity: 0; } }
        .sf-ny-wave { position: absolute; z-index: -1; bottom: 0; left: 0; width: 200%; height: 96px; fill: #0E6F9F; animation: sfNyWave 16s linear infinite; pointer-events: none; }
        .sf-ny-wave.is-front { z-index: 1; height: 66px; fill: #087EAD; fill-opacity: .9; animation-duration: 10s; animation-direction: reverse; }
        @keyframes sfNyWave { to { transform: translateX(-50%); } }
        @media (max-width: 859px) {
            .sf-ny-promo { padding-bottom: 104px; }
            .sf-ny-visual { order: 0; padding: 0; margin-top: 58px; margin-bottom: -56px; }
            .sf-ny-fireworks { display: none; }
        }
        @media (max-width: 759px) {
            .sf-ny-topbar-inner { gap: 10px; }
            .sf-ny-topbar .sf-ny-number > span, .sf-ny-topbar-wish, .sf-ny-topbar-date { display: none; }
            .sf-ny-topbar .sf-ny-number { font-size: 44px; }
            .sf-ny-topbar-text { flex-direction: column; flex-wrap: nowrap; font-size: 12.5px; line-height: 1.5; }
            .sf-ny-topbar-text strong { font-size: 14px; }
            .sf-ny-topbar-cta { min-height: 44px; padding: 0 13px; font-size: 13px; }
        }
        @media (max-width: 479px) {
            .sf-ny-facts { gap: 10px 16px; }
            .sf-ny-facts li + li::before { display: none; }
        }
        @media (prefers-reduced-motion: reduce) { .sf-ny-buoy, .sf-ny-lights::after, .sf-ny-wave, .sf-ny-fireworks g { animation: none; } }
