<?php

namespace App\Services;

use App\Models\Adder;
use App\Models\FinanceOption;
use App\Models\InverterTypeRate;
use App\Models\LoanApr;
use App\Models\LoanTerm;
use App\Models\ModuleType;
use App\Models\UtilityCompany;
use Illuminate\Support\Collection;

/**
 * The public Solar Quote tool's arithmetic: roof -> how many panels fit, bill
 * -> how many are needed, the battery tiers, the price from the CRM catalogue,
 * the savings and the monthly payments. See docs/solar-quote.md.
 *
 * The browser only sends choices (location, bill, coverage, battery tier,
 * equipment ids); every figure it shows comes back from here, and the saved
 * quote is recomputed here, never taken from the request.
 *
 * Only SELLING prices leave this class (module_types.amount,
 * inverter_type_rates.base_cost, adders.price). The internal_* cost columns and
 * labor_costs are never read.
 */
class SolarQuoteService
{
    private const SQFT_PER_M2 = 10.7639;

    private ?array $adderPrices = null;

    public function __construct(private GoogleSolarService $google)
    {
    }

    /** Utilities for the bill step, with the $/kWh the estimate assumes. */
    public function utilities(): array
    {
        return UtilityCompany::query()->orderBy('name')->get(['id', 'name'])
            ->map(fn ($utility) => [
                'id' => $utility->id,
                'name' => $utility->name,
                'rate' => $this->rateFor($utility->name),
            ])->values()->all();
    }

    /** Inverter systems that can be offered: [{id, name, base_cost}]. */
    public function inverters(): Collection
    {
        $pattern = (string) config('solar_quote.equipment.excluded_inverter_name_pattern');

        return InverterTypeRate::query()->with('inverter')->orderBy('id')->get()
            ->filter(fn ($rate) => $rate->inverter
                && ! $rate->inverter->trashed()
                && (float) $rate->base_cost > 0
                && ($pattern === '' || ! preg_match($pattern, $rate->inverter->name)))
            ->unique('inverter_type_id')
            ->map(fn ($rate) => [
                'id' => (int) $rate->inverter_type_id,
                'name' => $rate->inverter->name,
                'base_cost' => (float) $rate->base_cost,
            ])->values();
    }

    /** Panels sold with an inverter system: [{id, name, watts, price}]. */
    public function modules(int $inverterTypeId): Collection
    {
        return ModuleType::query()
            ->where('inverter_type_id', $inverterTypeId)
            ->where('value', '>', 0)
            ->where('amount', '>', 0)
            ->get(['id', 'name', 'value', 'amount'])
            ->map(fn ($module) => [
                'id' => (int) $module->id,
                'name' => $module->name,
                'watts' => (float) $module->value,
                'price' => (float) $module->amount,
            ])
            ->sortBy(fn ($module) => $module['price'] / $module['watts'])
            ->values();
    }

    /**
     * The whole estimate for one set of choices.
     *
     * @param  array  $in  lat, lng, roof_mode (solar_api|manual), polygons,
     *                     monthly_bill, utility_company_id, day_share (0-100),
     *                     coverage, battery, inverter_type_id, module_type_id,
     *                     bill (an uploaded bill's summary, see usage())
     */
    public function estimate(array $in): array
    {
        $equipment = $this->equipment($in);

        if (! $equipment) {
            return ['ok' => false, 'message' => 'No solar equipment is set up in the catalogue yet.'];
        }

        $roof = $this->roof($in, $equipment['module']['watts']);

        if ($roof['max_panels'] < 1) {
            return ['ok' => false, 'roof_missing' => true, 'message' => $roof['source'] === 'manual'
                ? 'That outline is too small for a solar panel. Trace the whole roof section.'
                : 'We could not measure this roof from imagery. Please outline it on the map.'];
        }

        $usage = $this->usage($in);
        [$tiers, $tierKey] = $this->offeredTiers($this->batteryTiers($usage, $equipment), $in['battery'] ?? null);
        $battery = collect($tiers)->firstWhere('key', $tierKey);

        $coverage = $this->coverage($roof, $usage, $equipment);
        $coverageKey = $in['coverage'] ?? null;
        $chosen = collect($coverage)->first(fn ($option) => $option['key'] === $coverageKey && $option['fits'])
            ?? collect($coverage)->first(fn ($option) => $option['key'] === '100' && $option['fits'])
            ?? collect($coverage)->firstWhere('key', 'max');

        $panels = $chosen['panels'];
        $production = $this->production($roof, $panels);
        $kw = $panels * $equipment['module']['watts'] / 1000;

        $price = $this->price($panels, $kw, $equipment, $battery);

        // Each coverage card also shows what it would cost with the chosen battery.
        foreach ($coverage as &$option) {
            $option['total'] = $this->price($option['panels'], $option['panels'] * $equipment['module']['watts'] / 1000, $equipment, $battery)['total'];
        }
        unset($option);

        foreach ($tiers as &$tier) {
            $tier['total'] = $this->price($panels, $kw, $equipment, $tier)['total'];
        }
        unset($tier);

        $savings = $this->savings($production, $usage, $battery['capacity_kwh'], $price['total'], $roof);

        return [
            'ok' => true,
            'roof' => [
                'source' => $roof['source'],
                'max_panels' => $roof['max_panels'],
                'usable_area_sqft' => round($roof['area_m2'] * self::SQFT_PER_M2),
                'roof_area_sqft' => round(($roof['roof_area_m2'] ?? $roof['area_m2']) * self::SQFT_PER_M2),
                'sunshine_hours' => $roof['sunshine_hours'] ?? null,
                'imagery_quality' => $roof['imagery_quality'] ?? null,
                'imagery_date' => $roof['imagery_date'] ?? null,
                'segments' => count($roof['segments'] ?? []),
            ],
            'usage' => $usage,
            'equipment' => [
                'inverter' => ['id' => $equipment['inverter']['id'], 'name' => $equipment['inverter']['name']],
                'module' => $equipment['module'],
                'battery' => ['label' => $equipment['battery']['label'], 'kwh' => $equipment['battery']['kwh']],
            ],
            'choices' => [
                'inverters' => $this->inverters()->map(fn ($inverter) => ['id' => $inverter['id'], 'name' => $inverter['name']])->all(),
                'modules' => $this->modules($equipment['inverter']['id'])->all(),
            ],
            'coverage' => $coverage,
            'selected_coverage' => $chosen['key'],
            'battery_tiers' => $tiers,
            'selected_battery' => $tierKey,
            'system' => [
                'panels' => $panels,
                'kw' => round($kw, 2),
                'production_kwh' => round($production),
                'covers_percent' => $usage['annual_kwh'] > 0 ? (int) round(min(1.5, $production / $usage['annual_kwh']) * 100) : 0,
                'roof_used_percent' => (int) round($panels / $roof['max_panels'] * 100),
                'kwh_per_kw' => $kw > 0 ? round($production / $kw) : 0,
            ],
            'price' => $price,
            'savings' => $savings,
            'finance' => $this->finance($price['total']),
        ];
    }

    /** The inverter system, panel and battery family the estimate uses. */
    private function equipment(array $in): ?array
    {
        $inverters = $this->inverters();

        if ($inverters->isEmpty()) {
            return null;
        }

        $wanted = (int) ($in['inverter_type_id'] ?? 0) ?: (int) config('solar_quote.equipment.default_inverter_type_id');
        $inverter = $inverters->firstWhere('id', $wanted);

        // An inverter with no panels to sell with it cannot be priced.
        $candidates = $inverter ? collect([$inverter])->merge($inverters) : $inverters;
        $modules = collect();
        foreach ($candidates as $candidate) {
            $modules = $this->modules($candidate['id']);
            if ($modules->isNotEmpty()) {
                $inverter = $candidate;
                break;
            }
        }

        if ($modules->isEmpty()) {
            return null;
        }

        $moduleId = (int) ($in['module_type_id'] ?? 0) ?: (int) config('solar_quote.equipment.default_module_type_id');
        $module = $modules->firstWhere('id', $moduleId) ?? $modules->first();

        return [
            'inverter' => $inverter,
            'module' => $module,
            'battery' => $this->batterySpec($inverter['name']),
        ];
    }

    private function batterySpec(string $inverterName): array
    {
        $specs = config('solar_quote.batteries', []);

        foreach ($specs as $spec) {
            if ($spec['match'] !== null && stripos($inverterName, $spec['match']) !== false) {
                return $spec;
            }
        }

        foreach ($specs as $spec) {
            if ($spec['match'] === null) {
                return $spec;
            }
        }

        return ['label' => 'Battery', 'kwh' => 10.0, 'included_units' => 0, 'first_adder' => null, 'additional_adder' => null, 'backup_adders' => []];
    }

    /**
     * How many panels the roof holds and what each one makes a year (AC kWh).
     * Google's panels are in its own layout order: the first N are the N-panel layout Google would build.
     */
    private function roof(array $in, float $moduleWatts): array
    {
        $energy = config('solar_quote.energy');

        if (($in['roof_mode'] ?? 'solar_api') === 'solar_api' && isset($in['lat'], $in['lng'])) {
            $insights = $this->google->buildingInsights((float) $in['lat'], (float) $in['lng']);

            if ($insights['found'] ?? false) {
                $scale = $moduleWatts / max(1, $insights['panel']['watts']) * $energy['dc_to_ac'];
                $perPanel = array_map(fn ($panel) => $panel['kwh'] * $scale, $insights['panels']);

                if (! $perPanel) {
                    $kwhPerPanel = $moduleWatts / 1000 * $this->kwhPerKwFromSunshine($insights);
                    $perPanel = array_fill(0, $insights['max_panels'], $kwhPerPanel);
                }

                return [
                    'source' => 'solar_api',
                    'max_panels' => min($insights['max_panels'], count($perPanel)),
                    'area_m2' => $insights['max_array_area_m2'],
                    'roof_area_m2' => $insights['roof_area_m2'],
                    'sunshine_hours' => $insights['max_sunshine_hours'],
                    'imagery_quality' => $insights['imagery_quality'],
                    'imagery_date' => $insights['imagery_date'],
                    'carbon_kg_per_kwh' => $insights['carbon_kg_per_mwh'] > 0 ? $insights['carbon_kg_per_mwh'] / 1000 : null,
                    'segments' => $insights['segments'],
                    'panel_kwh' => $perPanel,
                ];
            }

            return ['source' => 'none', 'max_panels' => 0, 'area_m2' => 0];
        }

        $area = 0.0;
        foreach ($in['polygons'] ?? [] as $polygon) {
            $area += self::polygonAreaM2($polygon);
        }

        $max = (int) floor($area * $energy['usable_roof_share'] / max(0.5, $energy['panel_footprint_m2']));

        return [
            'source' => 'manual',
            'max_panels' => $max,
            'area_m2' => $area * $energy['usable_roof_share'],
            'roof_area_m2' => $area,
            'panel_kwh' => array_fill(0, max(0, $max), $moduleWatts / 1000 * $energy['fallback_kwh_per_kw_year']),
        ];
    }

    private function kwhPerKwFromSunshine(array $insights): float
    {
        $hours = (float) ($insights['max_sunshine_hours'] ?? 0);

        return $hours > 0
            ? $hours * (float) config('solar_quote.energy.dc_to_ac')
            : (float) config('solar_quote.energy.fallback_kwh_per_kw_year');
    }

    /** Yearly AC kWh of the first N panels (Google's N-panel layout). */
    private function production(array $roof, int $panels): float
    {
        return array_sum(array_slice($roof['panel_kwh'], 0, $panels));
    }

    private function usage(array $in): array
    {
        $utilityId = (int) ($in['utility_company_id'] ?? 0);
        $utility = $utilityId ? UtilityCompany::query()->find($utilityId) : null;
        $rate = $this->rateFor($utility?->name);

        $bill = max(0.0, (float) ($in['monthly_bill'] ?? 0));
        $dayShare = min(0.95, max(0.05, ((float) ($in['day_share'] ?? 50)) / 100));
        $monthlyKwh = $rate > 0 ? $bill / $rate : 0;
        $annual = $monthlyKwh * 12;

        // An uploaded bill (UtilityBillReader::summarize) gives the use itself
        // and the rate it was billed at; the typed bill amount is then ignored.
        $fromBill = ($in['bill']['usable'] ?? false) && ($in['bill']['annual_kwh'] ?? 0) > 0;
        if ($fromBill) {
            $annual = (float) $in['bill']['annual_kwh'];
            $rate = (float) $in['bill']['rate'];
            $monthlyKwh = $annual / 12;
            $bill = $monthlyKwh * $rate;
        }

        $daily = $annual / 365;

        return [
            'source' => $fromBill ? 'bill' : 'typed',
            'bill_basis' => $fromBill ? ($in['bill']['basis'] ?? null) : null,
            'utility' => $utility?->name,
            'rate' => $rate,
            'monthly_bill' => round($bill, 2),
            'monthly_kwh' => round($monthlyKwh),
            'annual_kwh' => round($annual),
            'daily_kwh' => round($daily, 1),
            'day_share' => (int) round($dayShare * 100),
            'day_kwh' => round($daily * $dayShare, 1),
            'night_kwh' => round($daily * (1 - $dayShare), 1),
        ];
    }

    /** $/kWh for a utility, by the first configured name fragment it contains. */
    public function rateFor(?string $utilityName): float
    {
        if ($utilityName) {
            foreach (config('solar_quote.tariff.rates', []) as $fragment => $rate) {
                if (stripos($utilityName, $fragment) !== false) {
                    return (float) $rate;
                }
            }
        }

        return (float) config('solar_quote.tariff.default_rate', 0.33);
    }

    /** Each coverage choice: the panels it needs and whether the roof holds them. */
    private function coverage(array $roof, array $usage, array $equipment): array
    {
        $options = [];
        $max = $roof['max_panels'];
        $cumulative = [];
        $sum = 0.0;
        foreach (array_slice($roof['panel_kwh'], 0, $max) as $i => $kwh) {
            $sum += $kwh;
            $cumulative[$i + 1] = $sum;
        }
        $average = $max > 0 ? $cumulative[$max] / $max : 0;

        foreach (config('solar_quote.coverage_options', []) as $option) {
            if ($option['share'] === null) {
                $panels = $max;
                $fits = true;
                $needed = $max;
            } else {
                $target = $usage['annual_kwh'] * $option['share'];
                $panels = null;
                foreach ($cumulative as $count => $kwh) {
                    if ($kwh >= $target) {
                        $panels = $count;
                        break;
                    }
                }
                $fits = $panels !== null;
                $needed = $fits ? $panels : (int) ceil($target / max(1, $average));
                $panels = max(1, $fits ? $panels : $max);
            }

            $production = $cumulative[$panels] ?? 0;

            $options[] = [
                'key' => $option['key'],
                'label' => $option['label'],
                'share' => $option['share'],
                'panels' => $panels,
                'needed_panels' => $needed,
                'fits' => $fits,
                'kw' => round($panels * $equipment['module']['watts'] / 1000, 2),
                'production_kwh' => round($production),
                'covers_percent' => $usage['annual_kwh'] > 0 ? (int) round($production / $usage['annual_kwh'] * 100) : 0,
            ];
        }

        return $options;
    }

    private function batteryTiers(array $usage, array $equipment): array
    {
        $spec = $equipment['battery'];
        $energy = config('solar_quote.energy');
        $maxUnits = (int) config('solar_quote.max_battery_units', 4);
        $included = (int) ($spec['included_units'] ?? 0);
        $tiers = [];

        foreach (config('solar_quote.battery_tiers', []) as $tier) {
            $needed = $usage['night_kwh'] * $tier['night_share'];
            $units = $tier['night_share'] > 0
                ? max($included, 1, (int) ceil($needed / max(0.1, $spec['kwh'])))
                : $included;
            $capped = $units > $maxUnits;
            $units = min($units, max($maxUnits, $included));

            $paid = max(0, $units - $included);
            $first = $this->adderPrice($spec['first_adder'] ?? null);
            $additional = $this->adderPrice($spec['additional_adder'] ?? null);
            $missing = false;

            $batteryPrice = 0.0;
            for ($n = 1; $n <= $paid; $n++) {
                $unitPrice = ($n === 1 && $included === 0 && ($spec['first_adder'] ?? null)) ? $first : $additional;
                $missing = $missing || $unitPrice === null;
                $batteryPrice += (float) $unitPrice;
            }

            $backup = 0.0;
            if ($tier['night_share'] > 0) {
                foreach ($spec['backup_adders'] ?? [] as $adder) {
                    $price = $this->adderPrice($adder);
                    $missing = $missing || $price === null;
                    $backup += (float) $price;
                }
            }

            $capacity = $units * $spec['kwh'];
            $usable = $capacity * $energy['battery_usable_share'];
            $hourly = $usage['daily_kwh'] / 24;

            // A system that ships with a battery (Tesla) still stores solar for
            // the evening on the "no battery" tier, but without the backup
            // equipment it cannot carry the home through an outage.
            $selfUseOnly = $tier['night_share'] == 0 && $units > 0;
            $label = $selfUseOnly ? 'Included battery only' : $tier['label'];
            $blurb = $selfUseOnly
                ? 'The '.$spec['label'].' that comes with the system stores daytime solar for the evening. No outage backup.'
                : $tier['blurb'];
            $backupUsable = $selfUseOnly ? 0 : $usable;

            $tiers[] = [
                'key' => $tier['key'],
                'label' => $label,
                'blurb' => $blurb,
                'stays_on' => $tier['stays_on'],
                'night_share' => $tier['night_share'],
                'units' => $units,
                'included_units' => $included,
                'battery_label' => $spec['label'],
                'unit_kwh' => $spec['kwh'],
                'capacity_kwh' => round($capacity, 1),
                'battery_price' => round($batteryPrice),
                'backup_price' => round($backup),
                'price' => round($batteryPrice + $backup),
                'price_missing' => $missing,
                'capped' => $capped,
                'runtime_essentials_h' => $backupUsable > 0 ? (int) round($backupUsable / max(0.1, $energy['essentials_load_kw'])) : 0,
                'runtime_whole_h' => $backupUsable > 0 && $hourly > 0 ? round($backupUsable / $hourly, 1) : 0,
            ];
        }

        return $tiers;
    }

    /**
     * Tiers that need the same number of batteries are one choice to the
     * buyer: keep the most generous label of each, and map a chosen tier that
     * was folded away onto the one that replaced it.
     *
     * @return array{0: array, 1: string} the tiers, and the selected key
     */
    private function offeredTiers(array $tiers, ?string $wanted): array
    {
        $kept = [];
        $foldedInto = [];

        foreach ($tiers as $tier) {
            $group = $tier['night_share'] > 0 ? 'u'.$tier['units'] : 'none';
            if (isset($kept[$group])) {
                $foldedInto[$kept[$group]['key']] = $tier['key'];
            }
            $kept[$group] = $tier;
        }

        $offered = array_values($kept);
        $keys = array_column($offered, 'key');

        $selected = $wanted;
        while ($selected !== null && ! in_array($selected, $keys, true) && isset($foldedInto[$selected])) {
            $selected = $foldedInto[$selected];
        }

        return [$offered, in_array($selected, $keys, true) ? $selected : 'none'];
    }

    /** Line items from the catalogue's selling prices, with the markup on each. */
    private function price(int $panels, float $kw, array $equipment, array $battery): array
    {
        $module = $equipment['module'];
        $markup = 1 + (float) config('solar_quote.pricing.markup_percent', 0) / 100;

        $lines = [[
            'key' => 'panels',
            'label' => 'Solar panels',
            'detail' => sprintf('%d x %s (%s W)', $panels, $module['name'], rtrim(rtrim(number_format($module['watts'], 1), '0'), '.')),
            'amount' => $panels * $module['price'],
        ], [
            'key' => 'system',
            'label' => (string) config('solar_quote.pricing.base_cost_label'),
            'detail' => $equipment['inverter']['name'].' system',
            'amount' => $equipment['inverter']['base_cost'],
        ]];

        if ($battery['units'] > 0) {
            $detail = sprintf('%d x %s (%s kWh)', $battery['units'], $battery['battery_label'], $battery['capacity_kwh']);
            if ($battery['included_units'] > 0) {
                $detail .= sprintf(' - %d included with the %s system', $battery['included_units'], $equipment['inverter']['name']);
            }
            $lines[] = ['key' => 'battery', 'label' => 'Battery storage', 'detail' => $detail, 'amount' => $battery['battery_price']];
        }

        if ($battery['backup_price'] > 0) {
            $lines[] = ['key' => 'backup', 'label' => 'Backup equipment', 'detail' => 'Switches your home to the battery in an outage', 'amount' => $battery['backup_price']];
        }

        foreach ($lines as &$line) {
            $line['amount'] = round($line['amount'] * $markup);
        }
        unset($line);

        $total = array_sum(array_column($lines, 'amount'));
        $spread = (float) config('solar_quote.pricing.range_percent', 5) / 100;

        return [
            'lines' => $lines,
            'total' => $total,
            'low' => round($total * (1 - $spread), -2),
            'high' => round($total * (1 + $spread), -2),
            'per_watt' => $kw > 0 ? round($total / ($kw * 1000), 2) : 0,
        ];
    }

    /**
     * First-year and lifetime savings. Solar first covers daytime use; what is
     * left charges the battery for the night; the rest is exported at the
     * (much lower) export rate - how California's NEM 3.0 pays.
     */
    private function savings(float $production, array $usage, float $batteryKwh, float $total, array $roof): array
    {
        $tariff = config('solar_quote.tariff');
        $energy = config('solar_quote.energy');

        $annual = $usage['annual_kwh'];
        $dayUse = $annual * $usage['day_share'] / 100;
        $nightUse = $annual - $dayUse;

        $direct = min($production, $dayUse);
        $surplus = $production - $direct;
        $shifted = min($surplus, $batteryKwh * $energy['battery_usable_share'] * 365, $nightUse);
        $exported = $surplus - $shifted;

        $billYear = $usage['monthly_bill'] * 12;
        $floor = $tariff['minimum_monthly_bill'] * 12;
        $year1 = ($direct + $shifted) * $usage['rate'] + $exported * $tariff['export_rate'];
        $year1 = max(0.0, min($year1, $billYear - $floor));

        $lifetime = 0.0;
        $payback = null;
        for ($year = 0; $year < $energy['years']; $year++) {
            $lifetime += $year1 * ((1 - $energy['degradation_per_year']) ** $year) * ((1 + $tariff['escalation_per_year']) ** $year);
            if ($payback === null && $lifetime >= $total) {
                $payback = $year + 1;
            }
        }

        $co2 = ($roof['carbon_kg_per_kwh'] ?? null) ?: (float) config('solar_quote.co2_kg_per_kwh');

        return [
            'self_used_kwh' => round($direct),
            'battery_kwh' => round($shifted),
            'exported_kwh' => round($exported),
            'year1' => round($year1),
            'monthly' => round($year1 / 12),
            'new_monthly_bill' => round(max($tariff['minimum_monthly_bill'], $usage['monthly_bill'] - $year1 / 12)),
            'lifetime' => round($lifetime, -2),
            'years' => $energy['years'],
            'payback_years' => $payback,
            'co2_tons_per_year' => round($production * $co2 / 1000, 1),
            'export_rate' => $tariff['export_rate'],
            'escalation_percent' => $tariff['escalation_per_year'] * 100,
        ];
    }

    /** Monthly payment for each loan finance option's terms and APRs. */
    public function finance(float $total): array
    {
        $ids = config('solar_quote.finance.option_ids', []);
        $pattern = (string) config('solar_quote.finance.exclude_name_pattern');

        $options = FinanceOption::query()
            ->when($ids, fn ($query) => $query->whereIn('id', $ids))
            ->orderBy('name')->get(['id', 'name'])
            ->filter(fn ($option) => $ids || $pattern === '' || ! preg_match($pattern, $option->name));

        if ($options->isEmpty() || $total <= 0) {
            return ['cash' => $total, 'options' => []];
        }

        $terms = LoanTerm::query()->whereIn('finance_option_id', $options->pluck('id'))->get(['id', 'finance_option_id', 'year'])->keyBy('id');
        $aprs = LoanApr::query()->whereIn('loan_term_id', $terms->keys())->get(['loan_term_id', 'finance_option_id', 'apr', 'dealer_fee']);

        $plans = [];
        foreach ($aprs as $row) {
            $term = $terms->get($row->loan_term_id);
            $years = (int) preg_replace('/\D/', '', (string) $term?->year);

            // An APR filed under another option than its term's (one PPA
            // escalator sits on a Mosaic term) is not that loan's rate.
            if (! $term || $years < 1 || $years > 40
                || ($row->finance_option_id && (int) $row->finance_option_id !== (int) $term->finance_option_id)) {
                continue;
            }

            $apr = self::fraction((float) $row->apr);
            $fee = self::fraction((float) $row->dealer_fee);

            if ($apr < 0 || $apr > 0.4 || $fee < 0 || $fee >= 0.9) {
                continue;
            }

            $financed = $total / (1 - $fee);
            $months = $years * 12;
            $rate = $apr / 12;
            $monthly = $rate > 0 ? $financed * $rate / (1 - (1 + $rate) ** -$months) : $financed / $months;

            $plans[$term->finance_option_id][] = [
                'years' => $years,
                'apr_percent' => round($apr * 100, 2),
                'monthly' => round($monthly),
            ];
        }

        $result = [];
        foreach ($options as $option) {
            if (empty($plans[$option->id])) {
                continue;
            }
            $list = collect($plans[$option->id])->unique(fn ($p) => $p['years'].'-'.$p['apr_percent'])->sortBy('monthly')->values()->all();
            $result[] = ['name' => $option->name, 'best' => $list[0], 'plans' => $list];
        }

        usort($result, fn ($a, $b) => $a['best']['monthly'] <=> $b['best']['monthly']);

        return ['cash' => $total, 'options' => $result];
    }

    /** APRs / dealer fees are stored as fractions (0.0399), a few as percents (9.99). */
    private static function fraction(float $value): float
    {
        return $value > 1 ? $value / 100 : $value;
    }

    /** Selling price of an adder, found by its adder type's name; null when missing. */
    private function adderPrice(?string $typeName): ?float
    {
        if (! $typeName) {
            return null;
        }

        if ($this->adderPrices === null) {
            $this->adderPrices = [];
            Adder::query()
                ->join('adder_types', 'adder_types.id', '=', 'adders.adder_type_id')
                ->whereNull('adder_types.deleted_at')
                ->orderBy('adders.id')
                ->get(['adder_types.name', 'adders.price'])
                ->each(function ($row) {
                    $this->adderPrices[mb_strtolower(trim($row->name))] ??= (float) $row->price;
                });
        }

        return $this->adderPrices[mb_strtolower(trim($typeName))] ?? null;
    }

    /**
     * Area of a small lat/lng polygon in m2: projected onto a plane at its own
     * latitude (exact enough for a roof) and measured with the shoelace formula.
     *
     * @param  array<int, array{0: float, 1: float}|array{lat: float, lng: float}>  $points
     */
    public static function polygonAreaM2(array $points): float
    {
        $coords = [];
        foreach ($points as $point) {
            $lat = (float) ($point['lat'] ?? $point[0] ?? 0);
            $lng = (float) ($point['lng'] ?? $point[1] ?? 0);
            $coords[] = [$lat, $lng];
        }

        if (count($coords) < 3) {
            return 0.0;
        }

        $earth = 6378137.0;
        $lat0 = deg2rad(array_sum(array_column($coords, 0)) / count($coords));
        $xy = array_map(fn ($c) => [
            deg2rad($c[1]) * $earth * cos($lat0),
            deg2rad($c[0]) * $earth,
        ], $coords);

        $sum = 0.0;
        $n = count($xy);
        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $xy[$i];
            [$x2, $y2] = $xy[($i + 1) % $n];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return abs($sum) / 2;
    }
}
