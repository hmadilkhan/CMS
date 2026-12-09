<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\ProjectFollowUp;
use App\Models\ProjectZoneAssignment;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use App\Services\ZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The funding side's own assignment: a Funding Manager assigns a project to a
 * Funding Manager with a zone card note and optionally a follow-up, and the
 * department task - Operations' assignee and card note - never changes.
 */
class ZoneAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private int $employeeSeq = 0;

    private function fundingManager(bool $withEmployee = true): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);

        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Funding Manager']);

        foreach (['View Zones', 'Notes Section', 'Files Section', 'View Project', 'Dashboard'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission]));
        }

        $user->assignRole($role);

        if ($withEmployee) {
            $this->employeeFor($user);
        }

        return $user;
    }

    private function employeeFor(User $user): Employee
    {
        $this->employeeSeq++;

        return Employee::create([
            'name' => $user->name,
            'code' => 'EMP-ZONE-'.$this->employeeSeq,
            'email' => 'zone.employee'.$this->employeeSeq.'@example.com',
            'phone' => '555-444-44'.str_pad((string) $this->employeeSeq, 2, '0', STR_PAD_LEFT),
            'user_id' => $user->id,
        ]);
    }

    /** A project in Permitting, enrolled in Pre NTP, with an Operations assignee and card note. */
    private function enrolledProject(Employee $operationsAssignee): Project
    {
        Department::firstOrCreate(['id' => 4], ['name' => 'Permitting']);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 4, 'name' => 'Permit Pending']);
        Role::firstOrCreate(['name' => 'Service Manager']);

        $customer = Customer::create([
            'first_name' => 'Zone',
            'last_name' => 'Assign',
            'street' => '12 Zone Rd',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '555-444-4444',
            'email' => 'zone.assign@example.com',
            'sales_partner_id' => SalesPartner::create(['name' => 'Zone Partner'])->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 12,
            'inverter_qty' => 1,
        ]);

        CustomerFinance::create([
            'customer_id' => $customer->id,
            'finance_option_id' => FinanceOption::firstOrCreate(
                ['name' => 'Cash'],
                ['loan_id' => 0, 'holdback' => 0, 'dollar_watt_value' => 0, 'pto_restriction' => 0, 'no_of_days' => 0]
            )->id,
            'contract_amount' => 30000,
            'redline_costs' => 20000,
            'adders' => 0,
            'commission' => 2000,
            'dealer_fee' => 0,
            'dealer_fee_amount' => 0,
            'module_type_cost' => 120,
            'inverter_base_cost' => 1000,
        ]);

        $project = Project::create([
            'customer_id' => $customer->id,
            'department_id' => 4,
            'sub_department_id' => 1,
            'project_name' => 'Zone Assign Project',
            'code' => '9101',
            'budget' => 30000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        Task::create([
            'project_id' => $project->id,
            'employee_id' => $operationsAssignee->id,
            'department_id' => 4,
            'sub_department_id' => 1,
            'status' => 'In-Progress',
            'assign_to_notes' => 'Operations card note',
        ]);

        app(ZoneService::class)->enroll($project);

        return $project->refresh();
    }

    private function operationsEmployee(): Employee
    {
        $user = User::factory()->create(['user_type_id' => 1]);
        $user->assignRole(Role::firstOrCreate(['name' => 'Employee']));

        return $this->employeeFor($user);
    }

    public function test_assigning_on_the_zones_side_leaves_the_department_task_alone(): void
    {
        $operations = $this->operationsEmployee();
        $project = $this->enrolledProject($operations);
        $manager = $this->fundingManager();
        $colleague = $this->fundingManager();
        $tasksBefore = Task::where('project_id', $project->id)->get(['id', 'employee_id', 'status', 'assign_to_notes'])->toArray();

        $this->actingAs($manager)
            ->postJson(route('zones.assign'), [
                'project_id' => $project->id,
                'employee_id' => $colleague->employee->id,
                'note' => 'Waiting on lender docs',
            ])
            ->assertOk();

        $this->assertDatabaseHas('project_zone_assignments', [
            'project_id' => $project->id,
            'zone_id' => $project->zone_id,
            'employee_id' => $colleague->employee->id,
            'note' => 'Waiting on lender docs',
            'assigned_by' => $manager->id,
        ]);

        // Operations' assignee and card note are exactly as they were.
        $this->assertSame(
            $tasksBefore,
            Task::where('project_id', $project->id)->get(['id', 'employee_id', 'status', 'assign_to_notes'])->toArray()
        );
        $this->assertSame('Operations card note', $project->refresh()->notes->assign_to_notes);
        $this->assertSame('Waiting on lender docs', $project->zoneAssignment->note);
    }

    public function test_a_follow_up_goes_to_the_assignee_dashboard_and_replaces_the_previous_one(): void
    {
        $project = $this->enrolledProject($this->operationsEmployee());
        $manager = $this->fundingManager();

        foreach (['2026-12-10', '2026-12-15'] as $date) {
            $this->actingAs($manager)
                ->postJson(route('zones.assign'), [
                    'project_id' => $project->id,
                    'employee_id' => $manager->employee->id,
                    'note' => 'Call lender',
                    'follow_up' => 1,
                    'follow_up_date' => $date,
                ])
                ->assertOk();
        }

        $pending = ProjectFollowUp::where('project_id', $project->id)->where('status', 'Pending')->get();
        $this->assertCount(1, $pending, 'A new zone follow-up resolves the previous one.');
        $this->assertSame('2026-12-15', $pending->first()->follow_up_date->toDateString());
        $this->assertSame($project->zone_id, (int) $pending->first()->zone_id);
        $this->assertNull($pending->first()->department_id, 'No department, so no department query sees it.');

        $this->actingAs($manager)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Zone Assign Project')
            ->assertSee('Zone: Pre NTP');
    }

    public function test_a_zone_follow_up_does_not_resolve_an_operations_one(): void
    {
        $operations = $this->operationsEmployee();
        $project = $this->enrolledProject($operations);
        $manager = $this->fundingManager();

        $operationsFollowUp = ProjectFollowUp::create([
            'project_id' => $project->id,
            'employee_id' => $operations->id,
            'department_id' => 4,
            'sub_department_id' => 1,
            'follow_up_date' => '2026-12-20',
            'notes' => 'Operations reminder',
            'status' => 'Pending',
        ]);

        $this->actingAs($manager)
            ->postJson(route('zones.assign'), [
                'project_id' => $project->id,
                'employee_id' => $manager->employee->id,
                'follow_up' => 1,
                'follow_up_date' => '2026-12-12',
            ])
            ->assertOk();

        $this->assertSame('Pending', $operationsFollowUp->refresh()->status);
    }

    public function test_only_a_funding_manager_can_be_the_assignee(): void
    {
        $operations = $this->operationsEmployee();
        $project = $this->enrolledProject($operations);

        $this->actingAs($this->fundingManager())
            ->postJson(route('zones.assign'), [
                'project_id' => $project->id,
                'employee_id' => $operations->id,
            ])
            ->assertStatus(422);

        $this->assertSame(0, ProjectZoneAssignment::count());
    }

    public function test_a_follow_up_needs_a_date(): void
    {
        $project = $this->enrolledProject($this->operationsEmployee());
        $manager = $this->fundingManager();

        $this->actingAs($manager)
            ->postJson(route('zones.assign'), [
                'project_id' => $project->id,
                'employee_id' => $manager->employee->id,
                'follow_up' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('follow_up_date');
    }

    public function test_assigning_needs_the_view_zones_permission(): void
    {
        $operations = $this->operationsEmployee();
        $project = $this->enrolledProject($operations);
        $manager = $this->fundingManager();

        $this->actingAs($operations->user)
            ->postJson(route('zones.assign'), [
                'project_id' => $project->id,
                'employee_id' => $manager->employee->id,
            ])
            ->assertForbidden();
    }

    public function test_the_project_page_and_the_board_card_show_the_zone_assignee_and_note(): void
    {
        $project = $this->enrolledProject($this->operationsEmployee());
        $manager = $this->fundingManager();

        ProjectZoneAssignment::create([
            'project_id' => $project->id,
            'zone_id' => $project->zone_id,
            'employee_id' => $manager->employee->id,
            'note' => 'Funding side note',
            'assigned_by' => $manager->id,
        ]);

        $this->actingAs($manager)->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertSee('id="zoneAssignModal"', false)
            ->assertSee('Funding side note');

        // Enrolled at Pre NTP, so the card is in the Pre NTP box.
        $this->actingAs($manager)->get(route('zones.board', ['box' => 'pre_ntp']))
            ->assertOk()
            ->assertSee('Funding side note')
            ->assertDontSee('Operations card note');
    }
}
