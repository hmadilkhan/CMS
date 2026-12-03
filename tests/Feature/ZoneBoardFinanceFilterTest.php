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
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Zones board can be narrowed to one finance option, across every lane
 * and the archive view alike.
 */
class ZoneBoardFinanceFilterTest extends TestCase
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

    private function financeOption(string $name): FinanceOption
    {
        return FinanceOption::firstOrCreate(
            ['name' => $name],
            ['loan_id' => 0, 'holdback' => 0, 'dollar_watt_value' => 0, 'pto_restriction' => 0, 'no_of_days' => 0]
        );
    }

    private function projectIn(string $zoneSlug, string $name, ?FinanceOption $financeOption): Project
    {
        Department::firstOrCreate(['id' => 4], ['name' => 'Permitting']);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 4, 'name' => 'Permit Submitted']);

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

        $project = Project::create([
            'customer_id' => $customer->id,
            'department_id' => 4,
            'sub_department_id' => 1,
            'project_name' => $name.' Project',
            'code' => (string) random_int(10000, 99999),
        ]);

        app(ZoneService::class)->move($project, Zone::where('slug', $zoneSlug)->value('id'));

        return $project;
    }

    public function test_the_board_narrows_every_lane_to_one_finance_option(): void
    {
        $this->actingAs($this->fundingManager());
        $ppa = $this->financeOption('Prepaid PPA');
        $cash = $this->financeOption('Cash');

        $this->projectIn('pre_ntp', 'Alpha', $ppa);
        $this->projectIn('m1', 'Bravo', $ppa);
        $this->projectIn('ntp', 'Charlie', $cash);
        $this->projectIn('m2', 'Delta', null);

        // No filter: everything, and the dropdown offers each option.
        $this->get(route('zones.board'))
            ->assertOk()
            ->assertSee('id="zoneBoardFinance"', false)
            ->assertSee('Alpha Project')->assertSee('Charlie Project')->assertSee('Delta Project')
            ->assertSee('<option value="'.$ppa->id.'"', false)
            ->assertSee('<option value="'.$cash->id.'"', false);

        // One option: its projects in every lane, nothing else.
        $this->get(route('zones.board', ['finance' => $ppa->id]))
            ->assertOk()
            ->assertSee('Alpha Project')->assertSee('Bravo Project')
            ->assertDontSee('Charlie Project')->assertDontSee('Delta Project');

        // The deals with no finance option at all.
        $this->get(route('zones.board', ['finance' => 'none']))
            ->assertOk()
            ->assertSee('Delta Project')
            ->assertDontSee('Alpha Project')->assertDontSee('Charlie Project');
    }

    public function test_the_filter_applies_to_the_archive_view_and_keeps_a_removed_option_reachable(): void
    {
        $this->actingAs($this->fundingManager());
        $old = $this->financeOption('Old Lender');
        $cash = $this->financeOption('Cash');

        $this->projectIn('archived', 'Echo', $old);
        $this->projectIn('archived', 'Foxtrot', $cash);

        // Removed from Finance Options, still on a project's deal.
        $old->delete();

        $this->get(route('zones.board', ['archived' => 1, 'finance' => $old->id]))
            ->assertOk()
            ->assertSee('<option value="'.$old->id.'"', false)
            ->assertSee('Echo Project')
            ->assertDontSee('Foxtrot Project');
    }
}
