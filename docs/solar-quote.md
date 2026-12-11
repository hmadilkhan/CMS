# Solar Quote - the public "how much solar fits on my roof" tool

A homeowner enters their address, the roof is measured, they give their bill and
how they use electricity, pick how much of it solar should cover and how much
battery backup they want, and get an estimate priced from **this CRM's own
catalogue**. Submitting books a free site visit; the quote lands in the CRM under
**Solar Quotes**.

No login. It runs on its own subdomain (or under `/solar-quote` locally).

## Where things are

| Piece | File |
|---|---|
| Config - every assumption and knob | `config/solar_quote.php` |
| Arithmetic (sizing, tiers, price, savings, finance) | `app/Services/SolarQuoteService.php` |
| Google Solar API + Geocoding, cached | `app/Services/GoogleSolarService.php` |
| Reading an uploaded bill (Claude) + its yearly use | `app/Services/UtilityBillReader.php` |
| Public endpoints | `app/Http/Controllers/SolarQuoteController.php`, `routes/solar-quote.php` |
| CRM list / detail / status | `app/Http/Controllers/SolarQuoteLeadController.php`, `resources/views/solar-quotes/*` |
| Page shell | `resources/views/solar-quote/app.blade.php` |
| Front end (vanilla JS + CSS, no build step) | `public/assets/solar-quote/app.js`, `app.css` |
| Tables | `solar_quotes` (`App\Models\SolarQuote`), `solar_quote_bills` (`App\Models\SolarQuoteBill`) |
| Permission | `Solar Quotes` (Admin; Super Admin passes every gate) |
| Tests | `tests/Feature/SolarQuoteTest.php` |

## The steps

1. **Address** - address suggestions (US only) from the **Places API (New)**
   (`AutocompleteSuggestion`), drawn by `app.js` under the page's own input. The
   legacy `google.maps.places.Autocomplete` widget is closed to Google projects
   made after March 2025 and does not work on ours - do not go back to it. If
   suggestions are unavailable, "Find my roof" geocodes on the server. The pin is draggable onto the roof.
2. **Roof** - `GET roof` asks the Solar API for the building. Found: its best
   panel spots are drawn on the map, in Google's own layout order (the first N
   panels are Google's N-panel layout - do not re-sort them by energy). Later
   steps draw the panels the quote uses solid and the rest of the roof's as
   outlines, so the picture matches the roof step. Not found (or
   the visitor prefers) → they outline roof sections by clicking corners.
3. **Your home** - name, email, phone, utility, monthly bill, day/night split.
   Or **upload the electric bill (PDF)**: its usage replaces the bill slider
   (see "Upload your bill" below).
   Continuing **saves the quote** (`status = started`) - sales sees who sized a
   system and left.
4. **Solar** - coverage options (70 / 85 / 100 / 120 % of yearly use, or fill the
   roof); an option the roof cannot hold is disabled.
5. **Battery** - tiers by share of night-time use (none / essentials / most /
   whole / extended). Tiers needing the same number of batteries are folded into
   one (the more generous label).
6. **Review** - order summary (with inverter + panel pickers), savings,
   financing, roof map, details. Submit → `status = submitted`.

## Where every number comes from

**The browser never prices anything.** It sends choices (location, roof mode or
outline, bill, utility, day share, coverage, battery tier, inverter/module ids);
`POST estimate` returns every figure. `POST save` recomputes the estimate on the
server and stores that snapshot - a price in the request is ignored.

| Figure | Source |
|---|---|
| Panel price | `module_types.amount` (selling price) per panel; watts = `module_types.value` |
| System line | `inverter_type_rates.base_cost` of the chosen inverter type |
| Default inverter / panel | first inverter type with a rate / cheapest panel per watt for it (overridable in config) |
| Batteries | **prices** from `adders` by adder type name (`Enphase 10C First Battery`, `Tesla Expansion Battery`, `FranklinWH …`, `Tesla Backup Gateway`); **capacities** from `config('solar_quote.batteries')` - the catalogue has none |
| Monthly payments | `finance_options` → `loan_terms` → `loan_aprs`; standard amortisation on `price / (1 - dealer_fee)` |
| Utility rate ($/kWh) | `config('solar_quote.tariff.rates')`, matched on the utility's name - the catalogue has none |
| Roof size + per-panel energy | Solar API; or the outline's area × usable share ÷ panel footprint, at `fallback_kwh_per_kw_year` |

The formula mirrors the customer form's redline: `base_cost + panels × module amount`.
**Pricing is a placeholder**: `SOLAR_QUOTE_MARKUP_PERCENT` (default 0) is applied
to every line so they still add up, and the estimate is shown as a ±
`SOLAR_QUOTE_RANGE_PERCENT` range. With 0 markup the public sees the redline -
set the real markup before going live.

The `internal_*` cost columns and `labor_costs` are **never read**. A test
asserts none of their values appear in the estimate response.

### Sizing

- Monthly kWh = bill ÷ utility rate. Yearly = × 12. With a usable uploaded bill,
  the yearly kWh and the $/kWh come from the bill instead (`usage.source = bill`),
  and the monthly bill shown and stored = yearly kWh × that rate ÷ 12.
- Solar API: Google's panels are `panelCapacityWatts` (400 W); each one's yearly
  DC kWh is scaled to our panel's watts and × `dc_to_ac` (0.85). The panels needed
  for a coverage = the fewest panels, in Google's order, whose sum reaches the target.
- Outline: area (m², projected shoelace) × `usable_roof_share` ÷ `panel_footprint_m2`
  panels, each making `watts/1000 × fallback_kwh_per_kw_year`.

### Savings (NEM 3.0 shaped)

Solar first covers daytime use (day share), the surplus charges the battery for
the night (up to usable capacity × 365 and night use), the rest is exported at
`export_rate` ($0.08). Year-one savings are capped at the bill minus the fixed
charge floor. Lifetime adds `escalation_per_year` and subtracts
`degradation_per_year`; payback = first year the cumulative savings pass the
cash price.

### Batteries

- Enphase → IQ Battery 10C (10 kWh): first + additional adders.
- Tesla → Powerwall 3 (13.5 kWh). **The Tesla system's base cost already
  carries one Powerwall** (`included_units: 1`); more are `Tesla Expansion
  Battery`, and any backup tier adds `Tesla Backup Gateway`. Tesla's "no
  battery" tier is shown as "Included battery only": it stores solar for the
  evening (counts in savings) but has no outage runtime.
- Anything else (SolarEdge) → FranklinWH aPower 2 (AC-coupled).
- A missing adder price counts as $0 and sets `price_missing` on the tier.

### Financing quirks

- Options shown = those with a term + APR whose name does not match
  `/cash|ppa|tpo|lease/i`, or exactly `SOLAR_QUOTE_FINANCE_OPTION_IDS` if set.
- APRs / dealer fees are stored as fractions (`0.0399`) but a few as percents
  (`9.99`) - anything > 1 is divided by 100.
- An APR row whose `finance_option_id` differs from its term's option is
  skipped (production has a LightReach PPA escalator filed on a Mosaic term).

## Upload your bill

The visitor may upload their electric bill (PDF) on the "Your home" step.
Claude reads it and the quote is sized from the usage on it, which beats a
guessed bill amount.

- `POST bill` (`SolarQuoteController::bill`, limiter `solar_quote_bill`: 3 a
  minute and `SOLAR_QUOTE_BILL_PER_DAY` (6) a day per IP, `SOLAR_QUOTE_BILL_SITE_PER_DAY`
  (150) a day for the whole site). PDF only, `SOLAR_QUOTE_BILL_MAX_KB` (10 MB).
- The file goes to the **private** `local` disk (`storage/app/solar-quote-bills/`),
  never `public/`. Staff open it from the CRM quote page
  (`solar-quotes.bill`, `Solar Quotes` permission, only for its own quote).
- `UtilityBillReader::read()` sends the PDF to **Claude Opus 5.5** (`claude-opus-5-5`,
  effort high, JSON schema output, server-side refusal fallback) with the
  official `anthropic-ai/sdk`. ~10-15 s and ~10 cents a bill. The same file
  (sha256) read in the last 30 days is reused, not read again.
- `UtilityBillReader::summarize()` (plain arithmetic, tested) turns what was read
  into the yearly use. Best first: **12 months of history** summed (SCE's chart is
  kWh per day → × days in the month); **3-11 months** averaged × 12; **one billing
  period** kWh ÷ days × 365. The bill's own rate (current charges ÷ kWh) is used
  when it is between $0.10 and $0.80, else the utility's from `tariff.rates`.
  The utility name is matched to `utility_companies` (aliases SCE, PG&E, SDG&E...).
- **Not used to size** (the slider stays): a **net-metered bill** (solar already
  on the home - the kWh is net, not what the home uses), a document that is not
  an electric bill, or no usage found. The visitor is told why.
- The page gets a token, sends it as `bill_token` with estimate / save, and the
  server reads the summary from `solar_quote_bills`; the browser never sends
  the figures. The page sees usage and rate only (`publicSummary`), nothing
  personal. On save the bill row is linked to the quote (`solar_quote_id`).
- Off when `ANTHROPIC_API_KEY` is empty or `SOLAR_QUOTE_BILL_UPLOAD=false`: the
  upload box is not drawn and `POST bill` answers 503.
- Tested on 15 real customer bills (2026-12-11): SCE 12-month charts read within
  ±1 kWh/day. **PG&E bills carry no 12-month history**, so a PG&E bill is sized
  from one billing period (seasonal) - the page says so.

## Google setup

Two keys (both default to `GOOGLE_MAPS_API_KEY`):

- `SOLAR_QUOTE_MAPS_KEY` - **browser**: Maps JavaScript API + Places API (New).
  Restrict by HTTP referrer to the quote subdomain.
- `SOLAR_API_KEY` - **server**: Solar API + Geocoding API. Restrict by IP /
  API, never expose it.

The Solar API is billed per call: building insights are cached per location for
`SOLAR_API_CACHE_DAYS` (30), a "no building" answer for a day, and
`GET roof` is limited to 10/minute and `SOLAR_QUOTE_INSIGHTS_PER_DAY` (40) per
IP. Network / quota errors are not cached.

## Deploying on its own subdomain

1. Create the subdomain (e.g. `quote.solenenergyco.com`) in Hostinger and point
   its document root at **the same `public/` folder** as the CRM.
2. `.env`: `SOLAR_QUOTE_DOMAIN=quote.solenenergyco.com`, the two keys, optional
   `SOLAR_QUOTE_PHONE`, `SOLAR_QUOTE_NOTIFY_EMAILS` (comma separated),
   `SOLAR_QUOTE_MARKUP_PERCENT`.
3. Run the migrations from the deploy page (`solar_quotes` table + permission).
4. `php artisan config:clear` (and `route:clear` if routes are cached).

With `SOLAR_QUOTE_DOMAIN` set, the tool is `/` of that host and
`routes/solar-quote.php` is loaded **before** `web.php`, so it wins over the
CRM's `/` redirect there. Unset, it is served at `/solar-quote` on the main host.

## Gotchas

- **Assets live in `public/assets/solar-quote/`, not `public/solar-quote/`.** A
  public folder with the same name as the route makes the web server serve the
  folder (Apache 403, `php -S` 404) instead of the page.
- The page and CRM views render the drawn outline from `roof_polygons`; the
  Solar API panels are not stored (re-fetch from the cache if ever needed).
- The notification email links to the CRM using `APP_URL`, not the request host
  (which is the quote subdomain).
- Locally `.env` has no real Google key: the page shows "map not configured".
  For a headless run, stub `maps.googleapis.com` and the flow still works end to
  end (outline mode).
- No CAPTCHA yet: a hidden honeypot field + per-IP limits. Add one if spam shows up.
- Uploaded bills contain the homeowner's account number and address. They stay
  on the private disk and are sent only to Anthropic to be read; do not move
  them under `public/` or add them to the notification email.
