<?php

namespace Tests\Feature;

use App\Models\SolarQuote;
use App\Models\User;
use App\Models\UserType;
use App\Services\SolarQuoteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The public Solar Quote tool (docs/solar-quote.md): sizing, catalogue
 * pricing, battery tiers, financing, the Google Solar API roof, saving a
 * quote, and the CRM list.
 */
class SolarQuoteTest extends TestCase
{
    use RefreshDatabase;

    private int $enphase;

    private int $tesla;

    private int $sce;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'solar_quote.google.server_key' => 'test-key',
            'solar_quote.pricing.markup_percent' => 0,
            'solar_quote.pricing.range_percent' => 5,
            'solar_quote.finance.option_ids' => [],
        ]);

        $this->enphase = $this->inverter('Enphase', 3750, 1791.5);
        $this->tesla = $this->inverter('Tesla', 13750, 11500);
        $this->inverter('Existing (Expansion Project / Battery Only)', 3750, 1500);

        DB::table('module_types')->insert([
            ['inverter_type_id' => $this->enphase, 'name' => 'SEG-410-BMD-HV', 'value' => 410, 'amount' => 586, 'internal_module_cost' => 333.33],
            ['inverter_type_id' => $this->enphase, 'name' => 'Pricey 400', 'value' => 400, 'amount' => 900, 'internal_module_cost' => 444.44],
            ['inverter_type_id' => $this->tesla, 'name' => 'SEG-410-BMD-HV', 'value' => 410, 'amount' => 424, 'internal_module_cost' => 222.22],
        ]);

        foreach ([
            'Enphase 10C First Battery' => 10000,
            'Enphase 10C Additional Battery' => 8250,
            'Tesla Expansion Battery' => 8250,
            'Tesla Backup Gateway' => 2500,
        ] as $name => $price) {
            $typeId = DB::table('adder_types')->insertGetId(['name' => $name]);
            DB::table('adders')->insert(['adder_type_id' => $typeId, 'adder_unit_id' => 1, 'price' => $price]);
        }

        $this->sce = DB::table('utility_companies')->insertGetId(['name' => 'Southern California Edison']);
    }

    private function inverter(string $name, float $base, float $internal): int
    {
        $id = DB::table('inverter_types')->insertGetId(['name' => $name]);
        DB::table('inverter_type_rates')->insert([
            'inverter_type_id' => $id,
            'base_cost' => $base,
            'internal_base_cost' => $internal,
            'internal_labor_cost' => 777.77,
        ]);

        return $id;
    }

    /** A roughly 10 m x 11 m outline - 40 panels at the default assumptions. */
    private function polygon(): array
    {
        return [
            ['lat' => 34.0500, 'lng' => -118.25000],
            ['lat' => 34.0500, 'lng' => -118.24989],
            ['lat' => 34.0501, 'lng' => -118.24989],
            ['lat' => 34.0501, 'lng' => -118.25000],
        ];
    }

    private function choices(array $overrides = []): array
    {
        return array_merge([
            'lat' => 34.05,
            'lng' => -118.25,
            'roof_mode' => 'manual',
            'polygons' => [$this->polygon()],
            'monthly_bill' => 250,
            'utility_company_id' => $this->sce,
            'day_share' => 45,
            'coverage' => '100',
            'battery' => 'none',
        ], $overrides);
    }

    private function contact(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Dana',
            'last_name' => 'Rivera',
            'email' => 'Dana@Example.com',
            'phone' => '909-630-2052',
            'address' => '1 Test St, Los Angeles, CA 90012, USA',
            'city' => 'Los Angeles',
            'state' => 'CA',
            'zip' => '90012',
        ], $overrides);
    }

    private function fakeSolarApi(int $panels = 20, float $kwhEach = 500): void
    {
        $list = [];
        for ($i = 0; $i < $panels; $i++) {
            $list[] = [
                'center' => ['latitude' => 34.05 + $i * 0.00001, 'longitude' => -118.25],
                'orientation' => $i % 2 ? 'PORTRAIT' : 'LANDSCAPE',
                'yearlyEnergyDcKwh' => $kwhEach,
                'segmentIndex' => 0,
            ];
        }

        Http::fake([
            'solar.googleapis.com/*' => Http::response([
                'center' => ['latitude' => 34.05, 'longitude' => -118.25],
                'imageryDate' => ['year' => 2024, 'month' => 6, 'day' => 1],
                'imageryQuality' => 'HIGH',
                'solarPotential' => [
                    'maxArrayPanelsCount' => $panels,
                    'maxArrayAreaMeters2' => 40,
                    'maxSunshineHoursPerYear' => 1900,
                    'carbonOffsetFactorKgPerMwh' => 300,
                    'panelCapacityWatts' => 400,
                    'panelHeightMeters' => 1.879,
                    'panelWidthMeters' => 1.045,
                    'wholeRoofStats' => ['areaMeters2' => 120],
                    'roofSegmentStats' => [['pitchDegrees' => 20, 'azimuthDegrees' => 180, 'stats' => ['areaMeters2' => 60]]],
                    'solarPanels' => $list,
                ],
            ]),
        ]);
    }

    public function test_the_page_opens_without_logging_in(): void
    {
        $this->get(route('solar-quote.index'))
            ->assertOk()
            ->assertSee('How much solar fits on your roof?')
            ->assertSee('Southern California Edison');
    }

    public function test_an_estimate_is_priced_from_the_catalogue_and_never_shows_internal_costs(): void
    {
        $response = $this->postJson(route('solar-quote.estimate'), $this->choices())->assertOk();
        $estimate = $response->json();

        $this->assertSame('manual', $estimate['roof']['source']);
        $this->assertSame(40, $estimate['roof']['max_panels']);

        // The cheapest panel per watt for the default (first) inverter.
        $this->assertSame('Enphase', $estimate['equipment']['inverter']['name']);
        $this->assertSame('SEG-410-BMD-HV', $estimate['equipment']['module']['name']);

        // $250 at SCE's $0.36 = 8,333 kWh a year; 0.41 kW x 1,500 = 615 kWh per panel -> 14 panels.
        $this->assertSame(8333, (int) $estimate['usage']['annual_kwh']);
        $panels = $estimate['system']['panels'];
        $this->assertSame(14, $panels);

        $lines = collect($estimate['price']['lines'])->keyBy('key');
        $this->assertEquals($panels * 586, $lines['panels']['amount']);
        $this->assertEquals(3750, $lines['system']['amount']);
        $this->assertEquals($panels * 586 + 3750, $estimate['price']['total']);
        $this->assertEquals(round(($panels * 586 + 3750) * 0.95, -2), $estimate['price']['low']);

        // The "Existing" system is not on offer.
        $this->assertSame(['Enphase', 'Tesla'], collect($estimate['choices']['inverters'])->pluck('name')->all());

        $raw = $response->getContent();
        foreach (['internal', '1791.5', '333.33', '777.77', '11500'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }

    public function test_the_markup_is_applied_to_every_line(): void
    {
        config(['solar_quote.pricing.markup_percent' => 10]);

        $estimate = $this->postJson(route('solar-quote.estimate'), $this->choices())->assertOk()->json();
        $lines = collect($estimate['price']['lines'])->keyBy('key');

        $this->assertEquals(round(14 * 586 * 1.1), $lines['panels']['amount']);
        $this->assertEquals(round(3750 * 1.1), $lines['system']['amount']);
        $this->assertEquals($lines->sum('amount'), $estimate['price']['total']);
    }

    public function test_a_coverage_the_roof_cannot_hold_is_refused_and_the_roof_is_filled_instead(): void
    {
        $estimate = $this->postJson(route('solar-quote.estimate'), $this->choices(['monthly_bill' => 900, 'coverage' => '120']))->assertOk()->json();

        $option = collect($estimate['coverage'])->firstWhere('key', '120');
        $this->assertFalse($option['fits']);
        $this->assertGreaterThan(40, $option['needed_panels']);
        $this->assertSame('max', $estimate['selected_coverage']);
        $this->assertSame(40, $estimate['system']['panels']);
    }

    public function test_the_roof_comes_from_the_solar_api_and_is_cached(): void
    {
        $this->fakeSolarApi(20, 500);

        $roof = $this->getJson(route('solar-quote.roof', ['lat' => 34.05, 'lng' => -118.25]))->assertOk()->json();
        $this->assertTrue($roof['ok']);
        $this->assertSame(20, $roof['max_panels']);
        $this->assertCount(20, $roof['panels']);
        $this->assertSame('2024-06', $roof['imagery_date']);

        $estimate = $this->postJson(route('solar-quote.estimate'), $this->choices(['roof_mode' => 'solar_api', 'polygons' => null]))->assertOk()->json();
        $this->assertSame('solar_api', $estimate['roof']['source']);
        $this->assertSame(20, $estimate['roof']['max_panels']);

        // Google's 400 W panel made 500 kWh DC; ours is 410 W, less 15% to AC.
        $perPanel = 500 * 410 / 400 * 0.85;
        $panels = $estimate['system']['panels'];
        $this->assertSame((int) ceil(8333 / $perPanel), $panels);
        $this->assertEqualsWithDelta($panels * $perPanel, $estimate['system']['production_kwh'], 1);

        Http::assertSentCount(1);
    }

    public function test_a_roof_google_has_no_imagery_for_asks_for_an_outline(): void
    {
        Http::fake(['solar.googleapis.com/*' => Http::response(['error' => ['code' => 404]], 404)]);

        $this->getJson(route('solar-quote.roof', ['lat' => 34.05, 'lng' => -118.25]))
            ->assertOk()
            ->assertJson(['ok' => false, 'reason' => 'not_found']);

        $this->postJson(route('solar-quote.estimate'), $this->choices(['roof_mode' => 'solar_api', 'polygons' => null]))
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'roof_missing' => true]);
    }

    public function test_battery_tiers_are_priced_from_the_battery_adders(): void
    {
        // Night use 12.6 kWh. Essentials (4.4) and Most (8.8) need one 10 kWh
        // battery; Whole (12.6) and Extended (18.8) need two. Tiers needing the
        // same batteries are offered once, as the more generous one.
        $estimate = $this->postJson(route('solar-quote.estimate'), $this->choices(['battery' => 'extended']))->assertOk()->json();
        $tiers = collect($estimate['battery_tiers'])->keyBy('key');

        $this->assertSame(['none', 'most', 'extended'], $tiers->keys()->all());
        $this->assertSame(1, $tiers['most']['units']);
        $this->assertEquals(10000, $tiers['most']['price']);
        $this->assertSame(2, $tiers['extended']['units']);
        $this->assertEquals(10000 + 8250, $tiers['extended']['price']);

        $this->assertSame('extended', $estimate['selected_battery']);
        $battery = collect($estimate['price']['lines'])->firstWhere('key', 'battery');
        $this->assertEquals(18250, $battery['amount']);

        // A folded-away choice lands on the tier that replaced it.
        $again = $this->postJson(route('solar-quote.estimate'), $this->choices(['battery' => 'whole']))->json();
        $this->assertSame('extended', $again['selected_battery']);
        $again = $this->postJson(route('solar-quote.estimate'), $this->choices(['battery' => 'essentials']))->json();
        $this->assertSame('most', $again['selected_battery']);
    }

    public function test_a_tesla_system_carries_one_powerwall_and_backup_needs_the_gateway(): void
    {
        $estimate = $this->postJson(route('solar-quote.estimate'), $this->choices([
            'inverter_type_id' => $this->tesla,
            'battery' => 'none',
        ]))->assertOk()->json();
        $tiers = collect($estimate['battery_tiers'])->keyBy('key');

        $this->assertSame(1, $tiers['none']['units']);
        $this->assertEquals(0, $tiers['none']['price']);
        $this->assertEquals(0, $tiers['none']['runtime_whole_h']);
        $this->assertSame('Included battery only', $tiers['none']['label']);

        $backup = $tiers->first(fn ($tier) => $tier['key'] !== 'none' && $tier['units'] === 1);
        $this->assertEquals(2500, $backup['price']);
        $this->assertGreaterThan(0, $backup['runtime_whole_h']);

        $two = $tiers->first(fn ($tier) => $tier['units'] === 2);
        $this->assertEquals(8250 + 2500, $two['price']);
    }

    public function test_monthly_payments_use_the_loan_terms_and_leave_out_ppas(): void
    {
        $mosaic = DB::table('finance_options')->insertGetId(['name' => 'Mosaic Financing']);
        $ppa = DB::table('finance_options')->insertGetId(['name' => 'LightReach PPA']);
        DB::table('finance_options')->insert(['name' => 'Cash']);

        $term = DB::table('loan_terms')->insertGetId(['finance_option_id' => $mosaic, 'year' => '25 Years']);
        DB::table('loan_aprs')->insert(['loan_term_id' => $term, 'finance_option_id' => $mosaic, 'apr' => 0.0399, 'dealer_fee' => 0.2]);
        // Filed under the PPA but on Mosaic's term: not a Mosaic rate.
        DB::table('loan_aprs')->insert(['loan_term_id' => $term, 'finance_option_id' => $ppa, 'apr' => 0.035, 'dealer_fee' => 0]);
        $ppaTerm = DB::table('loan_terms')->insertGetId(['finance_option_id' => $ppa, 'year' => '25 Years']);
        DB::table('loan_aprs')->insert(['loan_term_id' => $ppaTerm, 'finance_option_id' => $ppa, 'apr' => 0.035, 'dealer_fee' => 0]);

        $finance = app(SolarQuoteService::class)->finance(20000);

        $this->assertSame(['Mosaic Financing'], array_column($finance['options'], 'name'));
        $plans = $finance['options'][0]['plans'];
        $this->assertCount(1, $plans);

        $financed = 20000 / (1 - 0.2);
        $rate = 0.0399 / 12;
        $expected = round($financed * $rate / (1 - (1 + $rate) ** -300));
        $this->assertEquals($expected, $plans[0]['monthly']);
        $this->assertEquals(3.99, $plans[0]['apr_percent']);
    }

    public function test_a_quote_is_saved_at_the_contact_step_and_completed_on_submit(): void
    {
        $first = $this->postJson(route('solar-quote.save'), $this->choices() + $this->contact() + ['stage' => 'details'])
            ->assertOk()->json();

        $this->assertDatabaseHas('solar_quotes', ['token' => $first['token'], 'status' => 'started', 'email' => 'dana@example.com', 'phone' => '(909) 630-2052']);

        // The browser cannot set the price: the server recomputes it.
        $this->postJson(route('solar-quote.save'), $this->choices(['battery' => 'most']) + $this->contact([
            'message' => 'Call after 5pm',
            'estimate_total' => 1,
        ]) + ['stage' => 'submit', 'token' => $first['token']])
            ->assertOk()
            ->assertJson(['reference' => $first['reference']]);

        $this->assertSame(1, SolarQuote::count());
        $quote = SolarQuote::first();
        $expected = app(SolarQuoteService::class)->estimate($this->choices(['battery' => 'most']));

        $this->assertSame('submitted', $quote->status);
        $this->assertNotNull($quote->submitted_at);
        $this->assertSame('most', $quote->battery_tier);
        $this->assertEquals($expected['price']['total'], (float) $quote->estimate_total);
        $this->assertSame(14, $quote->panels);
        $this->assertSame('Call after 5pm', $quote->message);
        $this->assertArrayNotHasKey('choices', $quote->estimate);

        // A submitted quote is not reopened: the same token starts a new one.
        $this->postJson(route('solar-quote.save'), $this->choices() + $this->contact() + ['stage' => 'details', 'token' => $first['token']])->assertOk();
        $this->assertSame(2, SolarQuote::count());
    }

    public function test_a_bad_phone_is_refused_and_a_bot_is_quietly_ignored(): void
    {
        $this->postJson(route('solar-quote.save'), $this->choices() + $this->contact(['phone' => '12345']) + ['stage' => 'details'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->postJson(route('solar-quote.save'), $this->choices() + $this->contact() + ['stage' => 'submit', 'website' => 'http://spam.example'])
            ->assertOk();

        $this->assertSame(0, SolarQuote::count());
    }

    public function test_the_crm_list_needs_the_solar_quotes_permission(): void
    {
        $quote = SolarQuote::create($this->contact(['email' => 'dana@example.com', 'phone' => '(909) 630-2052']) + [
            'status' => 'submitted', 'monthly_bill' => 250, 'panels' => 14, 'system_kw' => 5.74,
        ]);

        UserType::firstOrCreate(['name' => 'Admin']);
        $outsider = User::factory()->create(['user_type_id' => 1]);
        $this->actingAs($outsider)->get(route('solar-quotes.index'))->assertForbidden();

        $staff = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'Solar Quotes', 'guard_name' => 'web']));
        $staff->syncRoles([$role]);
        $staff = $staff->fresh();

        $this->actingAs($staff)->get(route('solar-quotes.index'))->assertOk()->assertSee($quote->reference)->assertSee('Dana Rivera');
        $this->actingAs($staff)->get(route('solar-quotes.index', ['search' => '6302052']))->assertOk()->assertSee($quote->reference);
        $this->actingAs($staff)->get(route('solar-quotes.show', $quote))->assertOk()->assertSee('1 Test St');

        $this->actingAs($staff)->put(route('solar-quotes.update', $quote), ['status' => 'contacted', 'staff_notes' => 'Left a voicemail'])
            ->assertRedirect(route('solar-quotes.show', $quote));
        $this->assertDatabaseHas('solar_quotes', ['id' => $quote->id, 'status' => 'contacted', 'staff_notes' => 'Left a voicemail']);
    }
}
