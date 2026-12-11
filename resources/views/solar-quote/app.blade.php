<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Solar quote for your home - {{ $brand['name'] }}</title>
    <meta name="description" content="Find your home on the map, see how many solar panels fit on your roof, and get an instant estimate with battery backup and financing.">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('assets/solar-quote/app.css') }}?v={{ filemtime(public_path('assets/solar-quote/app.css')) }}">
</head>
<body class="sq">
{{--
    The public Solar Quote tool - docs/solar-quote.md. The page is a shell:
    public/assets/solar-quote/app.js drives the steps, and every figure on it comes
    from POST estimate (SolarQuoteService).
--}}
<header class="sq-header">
    <a class="sq-brand" href="{{ $brand['website'] }}">
        <span class="sq-brand-mark" aria-hidden="true">
            <svg viewBox="0 0 32 32"><circle cx="16" cy="16" r="7"/><g stroke-width="2.4" stroke-linecap="round"><path d="M16 2.5v4M16 25.5v4M2.5 16h4M25.5 16h4M6.4 6.4l2.8 2.8M22.8 22.8l2.8 2.8M6.4 25.6l2.8-2.8M22.8 9.2l2.8-2.8"/></g></svg>
        </span>
        <span>{{ $brand['name'] }}</span>
    </a>
    <div class="sq-header-right">
        @if($brand['phone'])
            <a class="sq-header-phone" href="tel:{{ preg_replace('/[^0-9+]/', '', $brand['phone']) }}">{{ $brand['phone'] }}</a>
        @endif
        <button type="button" class="sq-btn sq-btn-ghost sq-btn-sm" data-action="restart" hidden>Start over</button>
        <a class="sq-header-logo" href="{{ $brand['website'] }}"><img src="{{ asset('assets/solar-quote/logo.png') }}" alt="{{ $brand['name'] }}" width="308" height="197"></a>
    </div>
</header>

<nav class="sq-steps" aria-label="Progress">
    <ol>
        <li data-step-dot="address"><span class="sq-dot">1</span><span class="sq-step-label">Address</span></li>
        <li data-step-dot="roof"><span class="sq-dot">2</span><span class="sq-step-label">Roof</span></li>
        <li data-step-dot="home"><span class="sq-dot">3</span><span class="sq-step-label">Your home</span></li>
        <li data-step-dot="solar"><span class="sq-dot">4</span><span class="sq-step-label">Solar</span></li>
        <li data-step-dot="battery"><span class="sq-dot">5</span><span class="sq-step-label">Battery</span></li>
        <li data-step-dot="review"><span class="sq-dot">6</span><span class="sq-step-label">Review</span></li>
    </ol>
</nav>

<main class="sq-main">
    {{-- The one map: moved into whichever step's .sq-map-slot is showing. --}}
    <div id="sq-map-home" hidden>
        <div class="sq-map-wrap" id="sq-map-wrap">
            <div id="sq-map" class="sq-map"></div>
            <div class="sq-map-toolbar" id="sq-draw-toolbar" hidden>
                <button type="button" class="sq-chip-btn" data-action="draw-undo">Undo point</button>
                <button type="button" class="sq-chip-btn" data-action="draw-finish">Finish section</button>
                <button type="button" class="sq-chip-btn" data-action="draw-clear">Clear all</button>
            </div>
            <div class="sq-map-hint" id="sq-map-hint" hidden></div>
        </div>
    </div>

    {{-- 1. ADDRESS --}}
    <section class="sq-step sq-split" data-step="address">
        <div class="sq-panel">
            <p class="sq-eyebrow">Free instant estimate</p>
            <h1 class="sq-title">How much solar fits on your roof?</h1>
            <p class="sq-lead">Enter your address. We measure your roof from satellite imagery, size a system to your electricity bill, and price it with the equipment we actually install.</p>
            <form class="sq-address-form" id="sq-address-form" autocomplete="off">
                <label class="sq-label" for="sq-address">Home address</label>
                <div class="sq-input-row">
                    <div class="sq-ac">
                        <input id="sq-address" class="sq-input" type="text" placeholder="1234 Main St, Los Angeles, CA" required
                               role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="sq-suggestions">
                        <ul class="sq-suggestions" id="sq-suggestions" role="listbox" aria-label="Address suggestions" hidden></ul>
                    </div>
                    <button class="sq-btn sq-btn-primary" type="submit">Find my roof</button>
                </div>
                <p class="sq-error" id="sq-address-error" hidden></p>
            </form>
            <div class="sq-confirm" id="sq-confirm" hidden>
                <p class="sq-confirm-address" id="sq-confirm-address"></p>
                <p class="sq-muted">Is the pin on your house? Drag it onto your roof if it is not.</p>
                <div class="sq-actions">
                    <button type="button" class="sq-btn sq-btn-primary" data-action="confirm-address">Yes, that's my home</button>
                </div>
            </div>
            <ul class="sq-trust">
                <li><strong>2 minutes</strong><span>No sign-up to see your numbers</span></li>
                <li><strong>Real prices</strong><span>From the equipment we install</span></li>
                <li><strong>No obligation</strong><span>A free site visit if you like it</span></li>
            </ul>
        </div>
        <div class="sq-map-slot"></div>
    </section>

    {{-- 2. ROOF --}}
    <section class="sq-step sq-split" data-step="roof" hidden>
        <div class="sq-panel">
            <p class="sq-eyebrow">Your roof</p>
            <div id="sq-roof-loading" class="sq-loading"><span class="sq-spinner"></span> Measuring your roof from satellite imagery…</div>
            <div id="sq-roof-auto" hidden>
                <h2 class="sq-title-sm">We measured your roof</h2>
                <p class="sq-muted">The blue rectangles are the best spots for panels, ranked by how much sun they get.</p>
                <div class="sq-stat-grid" id="sq-roof-stats"></div>
                <div class="sq-actions">
                    <button type="button" class="sq-btn sq-btn-primary" data-action="roof-continue">Looks right - continue</button>
                    <button type="button" class="sq-btn sq-btn-link" data-action="draw-mode">Draw my roof instead</button>
                </div>
            </div>
            <div id="sq-roof-manual" hidden>
                <h2 class="sq-title-sm">Outline your roof</h2>
                <p class="sq-muted" id="sq-manual-why"></p>
                <ol class="sq-howto">
                    <li>Click each corner of the roof section you want panels on.</li>
                    <li>Click <em>Finish section</em> (or the first point) to close it.</li>
                    <li>Add more sections if panels can go on several roof faces.</li>
                </ol>
                <div class="sq-stat-grid" id="sq-manual-stats"></div>
                <div class="sq-actions">
                    <button type="button" class="sq-btn sq-btn-primary" data-action="roof-continue" id="sq-manual-continue" disabled>Continue</button>
                    <button type="button" class="sq-btn sq-btn-link" data-action="auto-mode" id="sq-auto-back" hidden>Use the measured roof</button>
                </div>
            </div>
        </div>
        <div class="sq-map-slot"></div>
    </section>

    {{-- 3. YOUR HOME --}}
    <section class="sq-step" data-step="home" hidden>
        <form class="sq-card sq-card-narrow" id="sq-home-form" novalidate>
            <h2 class="sq-title-sm">A few questions about your home</h2>
            <p class="sq-muted">Your bill tells us how much electricity you use, so we can size the system to it.</p>
            <div class="sq-grid-2">
                <div class="sq-field"><label class="sq-label" for="sq-first">First name</label><input class="sq-input" id="sq-first" name="first_name" autocomplete="given-name" required></div>
                <div class="sq-field"><label class="sq-label" for="sq-last">Last name</label><input class="sq-input" id="sq-last" name="last_name" autocomplete="family-name" required></div>
                <div class="sq-field"><label class="sq-label" for="sq-email">Email</label><input class="sq-input" id="sq-email" name="email" type="email" autocomplete="email" placeholder="you@example.com" required></div>
                <div class="sq-field"><label class="sq-label" for="sq-phone">Phone</label><input class="sq-input" id="sq-phone" name="phone" type="tel" autocomplete="tel" placeholder="(555) 123-4567" required></div>
            </div>
            <input type="text" name="website" id="sq-website" class="sq-hp" tabindex="-1" autocomplete="off" aria-hidden="true">

            <div class="sq-field">
                <label class="sq-label" for="sq-utility">Electric utility</label>
                <select class="sq-input" id="sq-utility" name="utility_company_id">
                    <option value="">Not sure / other</option>
                    @foreach($utilities as $utility)
                        <option value="{{ $utility['id'] }}" data-rate="{{ $utility['rate'] }}">{{ $utility['name'] }}</option>
                    @endforeach
                </select>
            </div>

            @if($billUpload)
            <div class="sq-billup" id="sq-billup">
                <div class="sq-billup-pick" id="sq-billup-pick">
                    <div class="sq-billup-text">
                        <strong>Have your electric bill?</strong>
                        <span>Upload it as a PDF and we'll read your actual usage from it - no guessing.</span>
                    </div>
                    <label class="sq-btn sq-btn-ghost sq-btn-sm" for="sq-bill-file">Upload bill (PDF)</label>
                    <input type="file" id="sq-bill-file" accept="application/pdf,.pdf" hidden>
                </div>
                <div class="sq-billup-reading" id="sq-billup-reading" hidden>
                    <span class="sq-spinner"></span>
                    <span>Reading your bill… this can take up to a minute.</span>
                </div>
                <div class="sq-billup-result" id="sq-billup-result" hidden></div>
                <p class="sq-error" id="sq-billup-error" hidden></p>
                <p class="sq-billup-privacy">Your bill is read by AI (Anthropic's Claude) only to find your electricity use. {{ $brand['name'] }} keeps it private and uses it only for your quote.</p>
            </div>
            @endif

            <div class="sq-field" id="sq-bill-manual">
                <div class="sq-bill-head">
                    <label class="sq-label" for="sq-bill">Average monthly electric bill</label>
                    <div class="sq-bill-value">$<input id="sq-bill-input" type="number" min="10" max="10000" step="5" inputmode="numeric"></div>
                </div>
                <input type="range" class="sq-range" id="sq-bill" min="30" max="1000" step="5">
                <div class="sq-range-scale"><span>$30</span><span>$1,000+</span></div>
                <p class="sq-hint" id="sq-bill-kwh"></p>
            </div>

            <div class="sq-field">
                <span class="sq-label">When do you use most of your electricity?</span>
                <div class="sq-daynight" id="sq-daynight">
                    <div class="sq-day"><span class="sq-dn-icon" aria-hidden="true">☀</span><span class="sq-dn-name">Daytime</span><strong id="sq-day-pct">50%</strong></div>
                    <div class="sq-night"><span class="sq-dn-icon" aria-hidden="true">☾</span><span class="sq-dn-name">Evening &amp; night</span><strong id="sq-night-pct">50%</strong></div>
                </div>
                <input type="range" class="sq-range sq-range-dn" id="sq-dayshare" min="10" max="90" step="5" aria-label="Share of electricity used in the daytime">
                <div class="sq-presets" role="group" aria-label="Usage presets">
                    <button type="button" class="sq-preset" data-day="65">Home most of the day</button>
                    <button type="button" class="sq-preset" data-day="45">Typical household</button>
                    <button type="button" class="sq-preset" data-day="30">Away during the day</button>
                </div>
                <p class="sq-hint">Under California's NEM 3.0, solar you use yourself (or store in a battery) is worth far more than solar you send to the grid - so this changes your savings and the battery we suggest.</p>
            </div>
            <p class="sq-error" id="sq-home-error" hidden></p>
            <button type="submit" class="sq-btn sq-btn-primary sq-btn-block">See my solar plan</button>
            <p class="sq-fine">By continuing you agree that {{ $brand['name'] }} may contact you about your quote. We never sell your information.</p>
        </form>
    </section>

    {{-- 4. SOLAR --}}
    <section class="sq-step" data-step="solar" hidden>
        <div class="sq-wide">
            <p class="sq-eyebrow">Solar coverage</p>
            <h2 class="sq-title-sm">How much of your electricity should solar cover?</h2>
            <div class="sq-roofbar" id="sq-roofbar"></div>
            <div class="sq-metrics" id="sq-solar-metrics"></div>
            <div class="sq-two">
                <div class="sq-map-slot sq-map-slot-card"></div>
                <div class="sq-card">
                    <h3 class="sq-card-title">Coverage options</h3>
                    <div class="sq-options" id="sq-coverage-options"></div>
                    <button type="button" class="sq-btn sq-btn-primary sq-btn-block" data-action="goto" data-to="battery">Continue to battery backup</button>
                </div>
            </div>
        </div>
    </section>

    {{-- 5. BATTERY --}}
    <section class="sq-step" data-step="battery" hidden>
        <div class="sq-wide">
            <p class="sq-eyebrow">Battery backup</p>
            <h2 class="sq-title-sm">How much backup do you want?</h2>
            <div class="sq-battery-top" id="sq-battery-detail"></div>
            <div class="sq-tiers" id="sq-battery-tiers"></div>
            <div class="sq-actions">
                <button type="button" class="sq-btn sq-btn-ghost" data-action="goto" data-to="solar">Back</button>
                <button type="button" class="sq-btn sq-btn-primary" data-action="goto" data-to="review">Calculate my quote</button>
            </div>
        </div>
    </section>

    {{-- 6. REVIEW --}}
    <section class="sq-step" data-step="review" hidden>
        <div class="sq-wide">
            <h2 class="sq-title-sm">Review your solar package</h2>
            <p class="sq-muted">Check the details, then book a free site visit - an engineer confirms everything before you commit to anything.</p>
            <div class="sq-review">
                <div class="sq-review-main">
                    <div class="sq-tabs" role="tablist">
                        <button type="button" class="sq-tab is-active" data-tab="summary">Order summary</button>
                        <button type="button" class="sq-tab" data-tab="savings">Savings</button>
                        <button type="button" class="sq-tab" data-tab="financing">Financing</button>
                        <button type="button" class="sq-tab" data-tab="roofmap">Roof map</button>
                        <button type="button" class="sq-tab" data-tab="details">Details</button>
                    </div>
                    <div class="sq-card sq-tab-panel" data-panel="summary" id="sq-tab-summary"></div>
                    <div class="sq-card sq-tab-panel" data-panel="savings" id="sq-tab-savings" hidden></div>
                    <div class="sq-card sq-tab-panel" data-panel="financing" id="sq-tab-financing" hidden></div>
                    <div class="sq-card sq-tab-panel" data-panel="roofmap" hidden><div class="sq-map-slot sq-map-slot-card"></div></div>
                    <div class="sq-card sq-tab-panel" data-panel="details" id="sq-tab-details" hidden></div>
                </div>
                <aside class="sq-quote-card" id="sq-quote-card"></aside>
            </div>
        </div>
    </section>

    {{-- DONE --}}
    <section class="sq-step" data-step="done" hidden>
        <div class="sq-card sq-card-narrow sq-done">
            <div class="sq-done-icon" aria-hidden="true">✓</div>
            <h2 class="sq-title-sm">Your quote is in</h2>
            <p>Reference <strong id="sq-done-ref"></strong></p>
            <p class="sq-muted">A solar advisor will call you within one business day to book your free site visit. They will check the roof, your electrical panel and shading, and send a final proposal.</p>
            <button type="button" class="sq-btn sq-btn-ghost" data-action="restart">Start a new quote</button>
        </div>
    </section>
</main>

<div class="sq-overlay" id="sq-busy" hidden><span class="sq-spinner"></span></div>

<script>
    window.SolarQuote = {!! json_encode([
        'routes' => [
            'geocode' => route('solar-quote.geocode'),
            'roof' => route('solar-quote.roof'),
            'estimate' => route('solar-quote.estimate'),
            'save' => route('solar-quote.save'),
            'bill' => route('solar-quote.bill'),
        ],
        'billMaxKb' => $billMaxKb,
        'energy' => $energy,
        'defaultRate' => $defaultRate,
        'mapsKey' => (bool) $mapsKey,
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};
</script>
<script src="{{ asset('assets/solar-quote/app.js') }}?v={{ filemtime(public_path('assets/solar-quote/app.js')) }}"></script>
@if($mapsKey)
    <script async src="https://maps.googleapis.com/maps/api/js?key={{ urlencode($mapsKey) }}&libraries=places,geometry&callback=solarQuoteMapsReady&v=weekly"></script>
@endif
</body>
</html>
