<?php

/*
|--------------------------------------------------------------------------
| Solar Quote - the public "how much solar fits on my roof" tool
|--------------------------------------------------------------------------
|
| A homeowner finds their house on the map, the roof is measured (Google Solar
| API, or an outline they draw), they give their bill and usage, pick how much
| of it solar should cover and how much battery backup they want, and get an
| estimate built from the CRM's own catalogue: module_types (panels),
| inverter_type_rates (system base cost), adders (batteries) and finance
| options (monthly payments). See docs/solar-quote.md.
|
| Every number below is an ASSUMPTION used for an estimate. Prices are not set
| here - they come from the catalogue; the markup is the only pricing knob.
*/

return [

    // Serve the tool on its own host, e.g. "quote.solenenergyco.com". Empty =
    // serve it under `path` on the main host instead (local, tests).
    'domain' => env('SOLAR_QUOTE_DOMAIN'),
    'path' => env('SOLAR_QUOTE_PATH', 'solar-quote'),

    'brand' => [
        'name' => env('SOLAR_QUOTE_BRAND', 'Solen Energy'),
        'phone' => env('SOLAR_QUOTE_PHONE'),
        'website' => env('SOLAR_QUOTE_WEBSITE', 'https://solenenergyco.com'),
    ],

    'google' => [
        // Browser key: Maps JavaScript + Places. Restrict it by HTTP referrer.
        'maps_key' => env('SOLAR_QUOTE_MAPS_KEY', env('GOOGLE_MAPS_API_KEY')),
        // Server key: Solar API + Geocoding. Called from Laravel only.
        'server_key' => env('SOLAR_API_KEY', env('GOOGLE_MAPS_API_KEY')),
        // Lowest imagery quality accepted: HIGH, MEDIUM or LOW (BASE).
        'required_quality' => env('SOLAR_API_REQUIRED_QUALITY', 'MEDIUM'),
        // Building insights are cached per location (each call is billed).
        'cache_days' => (int) env('SOLAR_API_CACHE_DAYS', 30),
        // At most this many of Google's suggested panels are kept per house.
        'max_panels_kept' => 200,
        'timeout' => 15,
    ],

    // Requests per IP (the Solar API is paid, so the insights call is tighter).
    'limits' => [
        'per_minute' => (int) env('SOLAR_QUOTE_PER_MINUTE', 60),
        'insights_per_day' => (int) env('SOLAR_QUOTE_INSIGHTS_PER_DAY', 40),
        'saves_per_hour' => (int) env('SOLAR_QUOTE_SAVES_PER_HOUR', 20),
    ],

    // "Upload your bill": Claude reads a PDF electricity bill and the quote is
    // sized from the usage it shows. Off when ANTHROPIC_API_KEY is missing.
    'bill' => [
        'enabled' => (bool) env('SOLAR_QUOTE_BILL_UPLOAD', true),
        'model' => env('SOLAR_QUOTE_BILL_MODEL', 'claude-opus-5-5'),
        'effort' => env('SOLAR_QUOTE_BILL_EFFORT', 'high'),
        'max_kb' => (int) env('SOLAR_QUOTE_BILL_MAX_KB', 10240),
        'timeout' => (int) env('SOLAR_QUOTE_BILL_TIMEOUT', 150),
        // Each read is a paid API call: per visitor, and for the whole site.
        'per_day' => (int) env('SOLAR_QUOTE_BILL_PER_DAY', 6),
        'site_per_day' => (int) env('SOLAR_QUOTE_BILL_SITE_PER_DAY', 150),
        // The same file uploaded again is not read again within this many days.
        'reuse_days' => 30,
        // A bill's own $/kWh is used only inside this band, else the utility's.
        'rate_min' => 0.10,
        'rate_max' => 0.80,
        // Names on bills -> a fragment of the utility_companies name.
        'utility_aliases' => [
            'SCE' => 'Southern California Edison',
            'PG&E' => 'Pacific Gas',
            'SDG&E' => 'San Diego Gas',
            'LADWP' => 'Los Angeles Department of Water',
            'IID' => 'Imperial Irrigation',
            'SMUD' => 'Sacramento Municipal',
        ],
    ],

    // Who is emailed when a quote is submitted (comma separated). Empty = none.
    'notify_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('SOLAR_QUOTE_NOTIFY_EMAILS', ''))))),

    'pricing' => [
        // PLACEHOLDER - the client sets the real figure. Applied to every line
        // (catalogue selling price x (1 + markup)), so the lines still add up.
        'markup_percent' => (float) env('SOLAR_QUOTE_MARKUP_PERCENT', 0),
        // The estimate is shown as a range: total -/+ this many percent.
        'range_percent' => (float) env('SOLAR_QUOTE_RANGE_PERCENT', 5),
        // inverter_type_rates.base_cost is one line; this is how it is labelled.
        'base_cost_label' => 'Inverters, racking, installation & permits',
    ],

    'equipment' => [
        // null = the first inverter type with a rate (Enphase on production).
        'default_inverter_type_id' => env('SOLAR_QUOTE_DEFAULT_INVERTER_ID'),
        // null = the cheapest panel per watt for the chosen inverter.
        'default_module_type_id' => env('SOLAR_QUOTE_DEFAULT_MODULE_ID'),
        // Never offered (e.g. "Existing (Expansion Project / Battery Only)").
        'excluded_inverter_name_pattern' => '/existing|expansion|battery only/i',
    ],

    /*
     | Batteries. The catalogue has battery PRICES as adders (looked up here by
     | the adder type's name, so a price change in Operations flows through) but
     | no capacities, so the kWh lives here. The first entry whose `match` is in
     | the inverter type's name is used; `match => null` is the fallback.
     */
    'batteries' => [
        [
            'match' => 'Enphase',
            'label' => 'Enphase IQ Battery 10C',
            'kwh' => 10.0,
            'included_units' => 0,
            'first_adder' => 'Enphase 10C First Battery',
            'additional_adder' => 'Enphase 10C Additional Battery',
            'backup_adders' => [],
        ],
        [
            'match' => 'Tesla',
            'label' => 'Tesla Powerwall 3',
            'kwh' => 13.5,
            // The Tesla system's base cost already carries one Powerwall 3.
            'included_units' => 1,
            'first_adder' => null,
            'additional_adder' => 'Tesla Expansion Battery',
            'backup_adders' => ['Tesla Backup Gateway'],
        ],
        [
            'match' => null,
            'label' => 'FranklinWH aPower 2',
            'kwh' => 15.0,
            'included_units' => 0,
            'first_adder' => 'FranklinWH First Battery',
            'additional_adder' => 'FranklinWH Additional Battery',
            'backup_adders' => [],
        ],
    ],
    'max_battery_units' => 4,

    // Battery tiers: share of the home's NIGHT-time use the battery should hold.
    'battery_tiers' => [
        ['key' => 'none', 'label' => 'No battery', 'night_share' => 0, 'blurb' => 'Solar only - the grid covers nights and outages.',
            'stays_on' => []],
        ['key' => 'essentials', 'label' => 'Essentials', 'night_share' => 0.35, 'blurb' => 'Keeps the basics running in an outage.',
            'stays_on' => ['Refrigerator', 'Lights', 'Wi-Fi & phones', 'Outlets']],
        ['key' => 'most', 'label' => 'Most of the home', 'night_share' => 0.7, 'blurb' => 'Covers most of your evening use.',
            'stays_on' => ['Refrigerator', 'Lights', 'Wi-Fi & phones', 'Outlets', 'Furnace fan', 'Washer']],
        ['key' => 'whole', 'label' => 'Whole home overnight', 'night_share' => 1.0, 'blurb' => 'Runs the whole house from sunset to sunrise.',
            'stays_on' => ['Refrigerator', 'Lights', 'Wi-Fi & phones', 'Outlets', 'Furnace fan', 'Washer', 'Air conditioning', 'Well pump']],
        ['key' => 'extended', 'label' => 'Extended outages', 'night_share' => 1.5, 'blurb' => 'Rides through multi-day outages and PSPS shut-offs.',
            'stays_on' => ['Refrigerator', 'Lights', 'Wi-Fi & phones', 'Outlets', 'Furnace fan', 'Washer', 'Air conditioning', 'Well pump', 'EV charging (light)']],
    ],

    // How much of the yearly use solar should produce. "max" = fill the roof.
    'coverage_options' => [
        ['key' => '70', 'share' => 0.70, 'label' => '70% of my bill'],
        ['key' => '85', 'share' => 0.85, 'label' => '85% of my bill'],
        ['key' => '100', 'share' => 1.00, 'label' => '100% of my bill'],
        ['key' => '120', 'share' => 1.20, 'label' => '120% - room for an EV'],
        ['key' => 'max', 'share' => null, 'label' => 'Fill my roof'],
    ],

    'energy' => [
        // DC -> AC losses (inverter, wiring, soiling) applied to Google's DC figures.
        'dc_to_ac' => 0.85,
        // Yearly AC kWh per installed kW when the roof was drawn by hand.
        'fallback_kwh_per_kw_year' => 1500,
        // Drawn roofs: share of the outline that can hold panels (setbacks,
        // vents) and the roof space one panel needs, spacing included.
        'usable_roof_share' => 0.75,
        'panel_footprint_m2' => 2.1,
        // Battery: usable share of the rated kWh.
        'battery_usable_share' => 0.9,
        // Load assumed when only "essentials" run in an outage, in kW.
        'essentials_load_kw' => 0.6,
        'degradation_per_year' => 0.005,
        'years' => 25,
    ],

    'tariff' => [
        // Average residential $/kWh, matched against the utility's name.
        // Approximate 2026 figures - correct them as needed.
        'rates' => [
            'Los Angeles Department of Water' => 0.24,
            'Pacific Gas' => 0.41,
            'PG&E' => 0.41,
            'Southern California Edison' => 0.36,
            'San Diego Gas' => 0.43,
            'SDG&E' => 0.43,
            'Sacramento Municipal' => 0.19,
            'SMUD' => 0.19,
            'Imperial Irrigation' => 0.17,
            'Riverside' => 0.24,
            'Anaheim' => 0.24,
            'Pasadena' => 0.26,
            'Glendale' => 0.27,
            'Burbank' => 0.24,
        ],
        'default_rate' => 0.33,
        // What an exported kWh earns (California NEM 3.0 pays far below retail).
        'export_rate' => 0.08,
        'escalation_per_year' => 0.03,
        // The bill never drops below the utility's fixed charges.
        'minimum_monthly_bill' => 15,
    ],

    'finance' => [
        // Finance options shown as loans: every option with a term + APR whose
        // name does NOT match this (PPAs, TPO, leases and Cash are not loans).
        'exclude_name_pattern' => '/cash|ppa|tpo|lease/i',
        // Or name the ids to show, which overrides the pattern.
        'option_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('SOLAR_QUOTE_FINANCE_OPTION_IDS', ''))))),
    ],

    // Grid CO2 for the "environmental impact" line when Google has none, kg/kWh.
    'co2_kg_per_kwh' => 0.25,
];
