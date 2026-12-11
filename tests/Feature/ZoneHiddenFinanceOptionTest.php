<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\SubDepartment;
use App\Models\User;
use App\Models\UserType;
use App\Models\Zone;
use App\Services\ZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A finance option with "Show in Zones" = No (Cash, since 2026-12-11) keeps its
 * projects off the Funding Manager's Zones board: hidden from every lane and
 * box, never enrolled, and taken off by zones:remove-hidden-finance-options.
 */
class ZoneHiddenFinanceOptionTest extends TestCase
{
    use RefreshDatabase;

    private function fundingManager(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);
        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Funding Manager']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View Zones']));
        $user->assignRole($role);

        return $user;
    }

    private function financeOption(string $name, bool $showInZones): FinanceOption
    {
        return FinanceOption::create([
            'name' => $name,
            'loan_id' => 0, 'holdback' => 0, 'dollar_watt_value' => 0, 'pto_restriction' => 0, 'no_of_days' => 0,
            'show_in_zones' => $showInZones,
        ]);
    }

    private function project(string $name, ?FinanceOption $financeOption, int $departmentId = 4): Project
    {
        Department::firstOrCreate(['id' => $departmentId], ['name' => 'Department '.$departmentId]);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => $departmentId, 'name' => 'Lane']);

        $customer = Customer::create(['first_name' => $name, 'last_name' => 'Customer', 'sold_date' => now()->toDateString()]);

        if ($financeOption) {
            CustomerFinance::create([
                'customer_id' => $customer->id,
                'finance_option_id' => $financeOption->id,
                'contract_amount' => 30000,
                'redline_costs' => 20000,
                'adders' => 0,
                'commission' => 2000,
                'dealer_fee' => 0,
                'dealer_fee_amount' => 0,
                'module_type_cost' => 120,
                'inverter_base_cost' => 1000,
            ]);
        }

        return Project::create([
            'customer_id' => $customer->id,
            'department_id' => $departmentId,
            'sub_department_id' => 1,
            'project_name' => $name.' Project',
            'code' => (string) random_int(10000, 99999),
        ]);
    }

    /** Put a project in a zone directly, the way the old rules left Cash jobs there. */
    private function placeIn(Project $project, string $slug): Project
    {
        DB::table('projects')->where('id', $project->id)->update([
            'zone_id' => Zone::where('slug', $slug)->value('id'),
            'zone_entered_at' => now(),
        ]);

        return $project->refresh();
    }

    public function test_a_finance_option_is_shown_in_zones_unless_switched_off(): void
    {
        $this->assertTrue($this->financeOption('Mosaic', true)->refresh()->showsInZones());
        $this->assertTrue(FinanceOption::create(['name' => 'New Lender', 'loan_id' => 0])->refresh()->showsInZones(),
            'A new option is shown unless switched off.');
    }

    public function test_the_board_and_its_boxes_hide_a_project_whose_option_is_not_shown(): void
    {
        $this->actingAs($this->fundingManager());
        $cash = $this->financeOption('Cash', false);
        $loan = $this->financeOption('Mosaic', true);

        $this->placeIn($this->project('Alpha', $cash), 'm1');
        $this->placeIn($this->project('Bravo', $loan), 'm1');
        $this->placeIn($this->project('Charlie', null), 'm1');
        $this->placeIn($this->project('Delta', $cash), 'archived');
        $this->placeIn($this->project('Echo', $loan), 'archived');

        $this->get(route('zones.board'))
            ->assertOk()
            ->assertSee('Bravo Project')->assertSee('Charlie Project')
            ->assertDontSee('Alpha Project')
            // Not offered in the finance filter either.
            ->assertSee('<option value="'.$loan->id.'"', false)
            ->assertDontSee('<option value="'.$cash->id.'"', false)
            // The Archived badge counts only what its box shows.
            ->assertViewHas('boxCounts', fn ($counts) => ($counts[Zone::where('slug', 'archived')->value('id')] ?? 0) === 1);

        $this->get(route('zones.board', ['box' => 'archived']))
            ->assertOk()
            ->assertSee('Echo Project')
            ->assertDontSee('Delta Project');

        // Asking for the hidden option by id still shows nothing.
        $this->get(route('zones.board', ['finance' => $cash->id]))
            ->assertOk()
            ->assertDontSee('Alpha Project');
    }

    public function test_arriving_in_engineering_does_not_enroll_a_project_whose_option_is_not_shown(): void
    {
        $zones = app(ZoneService::class);
        $cash = $this->project('Cash', $this->financeOption('Cash', false), 3);
        $loan = $this->project('Loan', $this->financeOption('Mosaic', true), 3);
        $none = $this->project('None', null, 3);

        $zones->handleDepartmentArrival($cash, 3);
        $zones->handleDepartmentArrival($loan, 3);
        $zones->handleDepartmentArrival($none, 3);

        $this->assertNull($cash->refresh()->zone_id);
        $this->assertSame('Pre NTP', $loan->refresh()->zone->name);
        $this->assertSame('Pre NTP', $none->refresh()->zone->name);
        $this->assertDatabaseMissing('project_zone_movements', ['project_id' => $cash->id]);

        // The one-off catch-ups skip it too.
        $this->assertFalse($zones->backfill($cash->refresh(), Zone::where('slug', 'm1')->first()));
        $this->assertNull($cash->refresh()->zone_id);
    }

    public function test_the_command_takes_the_hidden_projects_off_and_keeps_worked_ones(): void
    {
        $cash = $this->financeOption('Cash', false);
        $loan = $this->financeOption('Mosaic', true);

        $plain = $this->placeIn($this->project('Plain', $cash), 'archived');
        $worked = $this->placeIn($this->project('Worked', $cash), 'm1');
        $skipped = $this->placeIn($this->project('Skipped', $cash), 'm2');
        $kept = $this->placeIn($this->project('Loan', $loan), 'm1');

        DB::table('project_zone_notes')->insert([
            'project_id' => $worked->id, 'zone_id' => $worked->zone_id, 'notes' => 'Called the customer',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('project_zone_movements')->insert([
            'project_id' => $plain->id, 'from_zone_id' => null, 'to_zone_id' => $plain->zone_id,
            'is_auto' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Dry run writes nothing.
        $this->artisan('zones:remove-hidden-finance-options', ['--dry-run' => true])->assertSuccessful();
        $this->assertNotNull($plain->refresh()->zone_id);

        $this->artisan('zones:remove-hidden-finance-options', ['--except' => [$skipped->id]])->assertSuccessful();

        $this->assertNull($plain->refresh()->zone_id);
        $this->assertNull($plain->zone_entered_at);
        $this->assertNotNull($worked->refresh()->zone_id, 'Zone notes keep it in place.');
        $this->assertNotNull($skipped->refresh()->zone_id, '--except leaves it alone.');
        $this->assertNotNull($kept->refresh()->zone_id, 'A shown option is never touched.');

        // History is kept, not deleted.
        $this->assertDatabaseHas('project_zone_movements', ['project_id' => $plain->id]);

        // Safe to run again.
        $this->artisan('zones:remove-hidden-finance-options')->assertSuccessful();
        $this->assertNotNull($worked->refresh()->zone_id);
    }

    public function test_the_finance_option_editor_saves_the_switch(): void
    {
        UserType::firstOrCreate(['name' => 'Admin']);
        $admin = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Super Admin']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'User Management']));
        $admin->assignRole($role);

        $form = [
            'name' => 'Zone Switch Financing',
            'loan_id' => 0, 'production_requirements' => 0, 'dealer_fee' => 0,
            'pto_restriction' => 0, 'holdback' => 0, 'milestone_enabled' => 0,
        ];

        $this->actingAs($admin)->post(route('finance.option.store'), $form + ['show_in_zones' => 0])
            ->assertSessionHasNoErrors();
        $option = FinanceOption::where('name', 'Zone Switch Financing')->firstOrFail();
        $this->assertFalse($option->showsInZones());

        $this->actingAs($admin)->post(route('finance.option.update'), $form + ['id' => $option->id, 'show_in_zones' => 1])
            ->assertSessionHasNoErrors();
        $this->assertTrue($option->refresh()->showsInZones());

        // A sender without the dropdown leaves it as it was.
        $this->actingAs($admin)->post(route('finance.option.update'), $form + ['id' => $option->id])
            ->assertSessionHasNoErrors();
        $this->assertTrue($option->refresh()->showsInZones());
    }
}
