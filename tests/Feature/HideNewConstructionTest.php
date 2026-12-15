<?php

namespace Tests\Feature;

use App\Http\Controllers\ProjectController;
use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use App\Models\Zone;
use App\Services\ZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * "Hide New Construction" on the projects board and the Zones board (client,
 * 2026-12-14): leaves projects.is_adu = 1 out of the lanes, the search and the
 * counts. The choice is remembered in the browser; the server only sees
 * hide_nc=1.
 */
class HideNewConstructionTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);
        $user = User::factory()->create(['user_type_id' => 1]);
        $user->syncRoles([Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'])]);
        $user->givePermissionTo(Permission::firstOrCreate(['name' => 'View Zones']));

        return $user->fresh();
    }

    private function project(string $name, bool $newConstruction, bool $ghost = false): Project
    {
        Department::firstOrCreate(['id' => 4], ['name' => 'Permitting']);
        SubDepartment::firstOrCreate(['id' => 9], ['name' => 'Permit Submitted', 'department_id' => 4]);

        $customer = Customer::create(['first_name' => $name, 'last_name' => 'Owner', 'sold_date' => now()->subMonth()->toDateString(), 'sales_partner_id' => SalesPartner::firstOrCreate(['name' => 'Board Partner'])->id]);

        CustomerFinance::create([
            'customer_id' => $customer->id,
            'finance_option_id' => FinanceOption::firstOrCreate(['name' => 'Prepaid PPA'], ['loan_id' => 0, 'holdback' => 0, 'dollar_watt_value' => 0, 'pto_restriction' => 0, 'no_of_days' => 0])->id,
            'contract_amount' => 30000, 'redline_costs' => 20000, 'adders' => 0, 'commission' => 2000,
            'dealer_fee' => 0, 'dealer_fee_amount' => 0, 'module_type_cost' => 120, 'inverter_base_cost' => 1000,
        ]);

        $project = Project::create([
            'customer_id' => $customer->id,
            'department_id' => 4,
            'sub_department_id' => 9,
            'project_name' => $name.' Project',
            'code' => (string) random_int(10000, 99999),
            'is_adu' => $newConstruction ? 1 : 0,
        ]);

        if ($ghost) {
            $employee = Employee::create(['name' => 'Emp '.$name, 'code' => 'E-'.$name, 'email' => strtolower($name).'@example.com', 'phone' => '555']);
            Task::create(['project_id' => $project->id, 'employee_id' => $employee->id, 'department_id' => 4, 'sub_department_id' => 9]);
            // On the Pre-Inspection lane: install date entered, MSA request open.
            $project->update(['solar_install_date' => now()->toDateString(), 'pre_inspection_lane_at' => now()]);
        }

        return $project;
    }

    public function test_the_projects_board_hides_new_construction_only_when_asked(): void
    {
        $this->actingAs($this->superAdmin());
        $this->project('Plain', false);
        $this->project('Builder', true);

        $shown = app(ProjectController::class)->projectQuery(new Request(['id' => 'all']));
        $this->assertEqualsCanonicalizing(['Plain Project', 'Builder Project'], $shown['projects']->pluck('project_name')->all());
        $this->assertSame(0, $shown['hiddenNewConstruction']);

        $hidden = app(ProjectController::class)->projectQuery(new Request(['id' => 'all', 'hide_nc' => 1]));
        $this->assertSame(['Plain Project'], $hidden['projects']->pluck('project_name')->all());
    }

    public function test_the_pre_inspection_lane_and_the_search_obey_the_box_too(): void
    {
        $this->actingAs($this->superAdmin());
        $this->project('Ghosty', false, ghost: true);
        $this->project('Ghostbuild', true, ghost: true);

        $ghosts = fn (array $query) => app(ProjectController::class)->ghostProjects(new Request($query))->pluck('project_name')->all();

        $this->assertCount(2, $ghosts([]));
        $this->assertSame(['Ghosty Project'], $ghosts(['hide_nc' => 1]));

        // Searched for by name, a hidden project stays hidden (client decision).
        $result = app(ProjectController::class)->projectQuery(new Request(['id' => 'all', 'search' => 'Ghostbuild', 'hide_nc' => 1]));
        $this->assertCount(0, $result['projects']);
        $this->assertCount(0, $result['ghostProjects']);
        // Both lanes' hidden projects are counted for the note by the box.
        $this->assertSame(2, $result['hiddenNewConstruction']);
    }

    public function test_the_projects_page_has_the_checkbox(): void
    {
        $this->actingAs($this->superAdmin());

        $this->get(route('projects.index'))
            ->assertOk()
            ->assertSee('id="hideNewConstruction"', false)
            ->assertSee('Hide New Construction');
    }

    public function test_the_zones_board_hides_new_construction_from_lanes_search_and_box_counts(): void
    {
        $this->actingAs($this->superAdmin());
        $zones = app(ZoneService::class);
        $zones->move($this->project('Lane', false), Zone::where('slug', 'ntp')->value('id'));
        $zones->move($this->project('Laneframe', true), Zone::where('slug', 'm1')->value('id'));
        $zones->move($this->project('Boxed', false), Zone::where('slug', 'pre_ntp')->value('id'));
        $zones->move($this->project('Boxframe', true), Zone::where('slug', 'pre_ntp')->value('id'));

        $this->get(route('zones.board'))
            ->assertOk()
            ->assertSee('id="zoneBoardHideNc"', false)
            ->assertSee('Lane Project')->assertSee('Laneframe Project')
            ->assertSee('<span class="zone-archive-count">2</span>', false)
            ->assertDontSee('hidden)');

        $this->get(route('zones.board', ['hide_nc' => 1]))
            ->assertOk()
            ->assertSee('Lane Project')
            ->assertDontSee('Laneframe Project')
            ->assertSee('<span class="zone-archive-count">1</span>', false)
            ->assertSee('(1 hidden)');

        $this->get(route('zones.board', ['hide_nc' => 1, 'search' => 'Laneframe']))
            ->assertOk()
            ->assertDontSee('Laneframe Project');

        $this->get(route('zones.board', ['hide_nc' => 1, 'box' => 'pre_ntp']))
            ->assertOk()
            ->assertSee('Boxed Project')
            ->assertDontSee('Boxframe Project');
    }
}
