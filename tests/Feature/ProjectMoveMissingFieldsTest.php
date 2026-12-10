<?php

namespace Tests\Feature;

use App\Livewire\Project\ProjectFields\EditFields;
use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\ProjectInvoiceDetail;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A project may not leave a department until that department's required fields
 * are filled in. The refusal has to NAME those fields the way the project form
 * labels them - an unreadable "missing required fields4" left the user with
 * nothing to act on.
 */
class ProjectMoveMissingFieldsTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);

        $user = User::factory()->create(['user_type_id' => 1]);
        $user->assignRole(Role::firstOrCreate(['name' => 'Super Admin']));

        return $user;
    }

    /**
     * A project in Permitting with Installation staffed, so the move is only
     * ever stopped by the required-field check.
     *
     * @return array{project: Project, permitting: Department, installation: Department, installLane: SubDepartment, task: Task}
     */
    private function fixture(array $projectAttributes = []): array
    {
        $permitting = Department::create(['id' => 4, 'name' => 'Permitting']);
        $installation = Department::create(['id' => 5, 'name' => 'Installation']);

        $permittingLane = SubDepartment::create([
            'id' => 1,
            'department_id' => $permitting->id,
            'name' => 'Permit Submitted',
            'show_in_move_list' => 1,
        ]);
        $installLane = SubDepartment::create([
            'id' => 12,
            'department_id' => $installation->id,
            'name' => 'Install Not Scheduled',
            'show_in_move_list' => 1,
        ]);

        $permittingUser = User::factory()->create(['user_type_id' => 2]);
        $permittingUser->assignRole(Role::firstOrCreate(['name' => 'Manager']));
        $permittingEmployee = Employee::create([
            'name' => 'Permitting Manager',
            'code' => 'EMP-PERMIT',
            'email' => 'permitting.manager@example.com',
            'phone' => '555-111-1111',
            'user_id' => $permittingUser->id,
        ]);
        $permittingEmployee->department()->attach($permitting->id);

        $installUser = User::factory()->create(['user_type_id' => 2]);
        $installUser->assignRole(Role::firstOrCreate(['name' => 'Manager']));
        $installEmployee = Employee::create([
            'name' => 'Install Manager',
            'code' => 'EMP-INSTALL',
            'email' => 'install.manager@example.com',
            'phone' => '555-222-2222',
            'user_id' => $installUser->id,
        ]);
        $installEmployee->department()->attach($installation->id);

        $salesPartner = SalesPartner::create(['name' => 'Fields Sales Partner']);
        $customer = Customer::create([
            'first_name' => 'Fields',
            'last_name' => 'Customer',
            'street' => '9 Permit Rd',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '555-333-3333',
            'email' => 'fields.customer@example.com',
            'sales_partner_id' => $salesPartner->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 14,
            'inverter_qty' => 1,
        ]);

        $project = Project::create(array_merge([
            'customer_id' => $customer->id,
            'department_id' => $permitting->id,
            'sub_department_id' => $permittingLane->id,
            'project_name' => 'Missing Fields Project',
            'code' => '9200',
            'budget' => 28000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            // Past the NTP gate, which sits after this check.
            'ntp_approval_date' => '2026-07-01',
        ], $projectAttributes));

        $task = Task::create([
            'project_id' => $project->id,
            'employee_id' => $permittingEmployee->id,
            'department_id' => $permitting->id,
            'sub_department_id' => $permittingLane->id,
            'status' => 'In-Progress',
            'user_id' => $permittingUser->id,
        ]);

        return compact('project', 'permitting', 'installation', 'installLane', 'task');
    }

    private function requirePermittingFields(array $fields): void
    {
        $this->requireFields(4, $fields);
    }

    private function requireFields(int $departmentId, array $fields): void
    {
        foreach ($fields as $field) {
            DB::table('project_department_fields')->insert([
                'department_id' => $departmentId,
                'field_name' => $field,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function moveToInstallation(array $fixture)
    {
        return $this->actingAs($this->superAdmin())->postJson(route('move.project'), [
            'projectId' => $fixture['project']->id,
            'taskId' => $fixture['task']->id,
            'departmentId' => $fixture['installation']->id,
            'subDepartmentId' => $fixture['installLane']->id,
        ]);
    }

    public function test_the_refusal_names_the_missing_fields_and_the_department(): void
    {
        $this->requirePermittingFields(['permitting_approval_date', 'fire_review_required']);
        $fixture = $this->fixture(['fire_review_required' => null]);

        $response = $this->moveToInstallation($fixture)
            ->assertStatus(422)
            ->assertJson([
                'status' => 422,
                'requires' => 'department_fields',
                'department_name' => 'Permitting',
            ]);

        $this->assertEqualsCanonicalizing(
            ['Permit Approval Date', 'Fire Review Required'],
            $response->json('missing_field_labels')
        );

        $error = $response->json('error');

        $this->assertStringContainsString('Permitting', $error);
        $this->assertStringContainsString('Permit Approval Date', $error);
        $this->assertStringContainsString('Fire Review Required', $error);
        // The raw column name and the bare department id are gone.
        $this->assertStringNotContainsString('permitting_approval_date', $error);
        $this->assertStringNotContainsString('department.4', $error);

        $this->assertSame(
            $fixture['permitting']->id,
            (int) $fixture['project']->refresh()->department_id
        );
    }

    /**
     * The same project, sitting in Installation with Inspection to go to - the
     * department the HOA approval dates are now required to leave.
     */
    private function fixtureInInstallation(array $projectAttributes = []): array
    {
        $fixture = $this->fixture($projectAttributes);

        $inspection = Department::create(['id' => 6, 'name' => 'Inspection']);
        $inspectionLane = SubDepartment::create([
            'id' => 20,
            'department_id' => $inspection->id,
            'name' => 'Inspection New',
            'show_in_move_list' => 1,
        ]);

        $fixture['project']->update([
            'department_id' => $fixture['installation']->id,
            'sub_department_id' => $fixture['installLane']->id,
        ]);
        $fixture['task']->update(['status' => 'Completed']);

        $task = Task::create([
            'project_id' => $fixture['project']->id,
            'employee_id' => $fixture['task']->employee_id,
            'department_id' => $fixture['installation']->id,
            'sub_department_id' => $fixture['installLane']->id,
            'status' => 'In-Progress',
            'user_id' => $fixture['task']->user_id,
        ]);

        return array_merge($fixture, compact('inspection', 'inspectionLane') + ['task' => $task]);
    }

    private function moveToInspection(array $fixture)
    {
        return $this->actingAs($this->superAdmin())->postJson(route('move.project'), [
            'projectId' => $fixture['project']->id,
            'taskId' => $fixture['task']->id,
            'departmentId' => $fixture['inspection']->id,
            'subDepartmentId' => $fixture['inspectionLane']->id,
        ]);
    }

    public function test_only_the_empty_half_of_a_paired_requirement_is_listed(): void
    {
        $this->requireFields(5, ['hoa_approval_request_date', 'hoa_approval_date']);
        $fixture = $this->fixtureInInstallation([
            'hoa' => 'yes',
            'hoa_approval_request_date' => '2026-07-10',
        ]);

        $this->moveToInspection($fixture)
            ->assertStatus(422)
            ->assertJson(['missing_field_labels' => ['HOA Approval Date']]);
    }

    public function test_installation_no_longer_needs_the_monitoring_link(): void
    {
        // Required for a day (2026_12_09_000005); 2026_12_10_000001 removed the row.
        $this->assertFalse(
            DB::table('project_department_fields')
                ->where('department_id', 5)
                ->where('field_name', 'monitoring_link')
                ->exists()
        );

        $fixture = $this->fixtureInInstallation(['monitoring_link' => null]);
        $this->addInvoice($fixture['project'], 'material');
        $this->staff($fixture['inspection'], 'INSPECT');

        $this->moveToInspection($fixture)->assertOk()->assertJson(['status' => 200]);
        $this->assertSame($fixture['inspection']->id, (int) $fixture['project']->refresh()->department_id);
    }

    /**
     * The same project, sitting in Activation with Archived to go to.
     *
     * @return array{project: Project, activation: Department, archived: Department, archivedLane: SubDepartment, task: Task}
     */
    private function fixtureInActivation(array $projectAttributes = []): array
    {
        $fixture = $this->fixture($projectAttributes);

        $activation = Department::create(['id' => 10, 'name' => 'Activation']);
        $activationLane = SubDepartment::create([
            'id' => 40,
            'department_id' => $activation->id,
            'name' => 'Activation New',
            'show_in_move_list' => 1,
        ]);
        $archived = Department::create(['id' => 9, 'name' => 'Archived']);
        $archivedLane = SubDepartment::create([
            'id' => 41,
            'department_id' => $archived->id,
            'name' => 'Archived',
            'show_in_move_list' => 1,
        ]);
        $this->staff($archived, 'ARCHIVE');

        $fixture['project']->update([
            'department_id' => $activation->id,
            'sub_department_id' => $activationLane->id,
        ]);
        $fixture['task']->update(['status' => 'Completed']);

        $task = Task::create([
            'project_id' => $fixture['project']->id,
            'employee_id' => $fixture['task']->employee_id,
            'department_id' => $activation->id,
            'sub_department_id' => $activationLane->id,
            'status' => 'In-Progress',
            'user_id' => $fixture['task']->user_id,
        ]);

        return array_merge($fixture, compact('activation', 'archived', 'archivedLane') + ['task' => $task]);
    }

    private function moveToArchived(array $fixture)
    {
        return $this->actingAs($this->superAdmin())->postJson(route('move.project'), [
            'projectId' => $fixture['project']->id,
            'taskId' => $fixture['task']->id,
            'departmentId' => $fixture['archived']->id,
            'subDepartmentId' => $fixture['archivedLane']->id,
        ]);
    }

    public function test_activation_cannot_be_archived_without_the_monitoring_link(): void
    {
        $fixture = $this->fixtureInActivation(['monitoring_link' => '   ']);

        $response = $this->moveToArchived($fixture)
            ->assertStatus(422)
            ->assertJson([
                'status' => 422,
                'requires' => 'monitoring_link',
                'title' => 'Monitoring Link required',
            ]);

        // The refusal says why, and where to go to enter the link.
        $this->assertStringContainsString('Monitoring Link is empty', $response->json('error'));
        $this->assertStringContainsString('Activation tab', $response->json('error'));
        $this->assertNotEmpty($response->json('reason'));
        $this->assertStringContainsString('Activation tab', $response->json('steps.0'));
        $this->assertSame($fixture['activation']->id, (int) $fixture['project']->refresh()->department_id);

        $fixture['project']->update(['monitoring_link' => 'https://monitoring.example.com/site/9200']);

        $this->moveToArchived($fixture)->assertOk()->assertJson(['status' => 200]);
        $this->assertSame($fixture['archived']->id, (int) $fixture['project']->refresh()->department_id);
    }

    public function test_a_project_archived_before_still_needs_the_link_to_be_archived_again(): void
    {
        $fixture = $this->fixtureInActivation();

        // An old Archived stint makes moveProject() treat the move as
        // backwards and skip the department-field check; this rule still runs.
        Task::create([
            'project_id' => $fixture['project']->id,
            'employee_id' => $fixture['task']->employee_id,
            'department_id' => $fixture['archived']->id,
            'sub_department_id' => $fixture['archivedLane']->id,
            'status' => 'Completed',
            'user_id' => $fixture['task']->user_id,
        ]);

        $this->moveToArchived($fixture)
            ->assertStatus(422)
            ->assertJson(['requires' => 'monitoring_link']);
    }

    public function test_the_monitoring_link_can_be_entered_from_activation(): void
    {
        $fixture = $this->fixtureInActivation();
        // The form reads the customer's finance option when it mounts.
        CustomerFinance::create([
            'customer_id' => $fixture['project']->customer_id,
            'finance_option_id' => FinanceOption::firstOrCreate(
                ['name' => 'Prepaid PPA'],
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

        // Empty: the box is on Activation's form.
        Livewire::actingAs($this->superAdmin())
            ->test(EditFields::class, ['project' => $fixture['project']])
            ->assertSet('departmentId', 10)
            ->assertSee('Monitoring Link')
            ->set('monitoring_link', 'https://monitoring.example.com/site/9200')
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success')
            // Saved: the box is gone - a wrong link is fixed from Installation.
            ->assertDontSee('Monitoring Link');

        $this->assertSame('https://monitoring.example.com/site/9200', $fixture['project']->refresh()->monitoring_link);

        // With a link on file the form shows no box and never overwrites it.
        Livewire::actingAs($this->superAdmin())
            ->test(EditFields::class, ['project' => $fixture['project']])
            ->assertDontSee('Monitoring Link')
            ->set('monitoring_link', '')
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success');

        $this->assertSame('https://monitoring.example.com/site/9200', $fixture['project']->refresh()->monitoring_link);

        $this->moveToArchived($fixture)->assertOk();
    }

    public function test_moving_back_from_installation_does_not_need_the_monitoring_link(): void
    {
        $fixture = $this->fixtureInInstallation(['monitoring_link' => null]);

        // Permitting already has a task row for this project, so this is a
        // backward move and the required-field check does not run.
        $this->actingAs($this->superAdmin())->postJson(route('move.project'), [
            'projectId' => $fixture['project']->id,
            'taskId' => $fixture['task']->id,
            'departmentId' => $fixture['permitting']->id,
            'subDepartmentId' => 1,
        ])->assertOk();

        $this->assertSame($fixture['permitting']->id, (int) $fixture['project']->refresh()->department_id);
    }

    private function addInvoice(Project $project, string $type): ProjectInvoiceDetail
    {
        return ProjectInvoiceDetail::create([
            'project_id' => $project->id,
            'invoice_type' => $type,
            'invoice_date' => now()->toDateString(),
            'amount' => 1500,
            'file_name' => $type.'.pdf',
            'original_file_name' => $type.'.pdf',
            'file_path' => 'invoices/'.$type.'.pdf',
        ]);
    }

    public function test_inspection_is_refused_without_the_material_invoice(): void
    {
        $fixture = $this->fixtureInInstallation();
        // Labor alone does not open Inspection - it is PTO's invoice.
        $this->addInvoice($fixture['project'], 'labor');

        $response = $this->moveToInspection($fixture)
            ->assertStatus(422)
            ->assertJson(['status' => 422, 'requires' => 'invoices', 'missing_invoices' => ['Material']]);

        $this->assertStringContainsString('cannot be moved to Inspection until the Material invoice is created', $response->json('error'));
        $this->assertStringNotContainsString('Labor', $response->json('error'));
        $this->assertSame($fixture['installation']->id, (int) $fixture['project']->refresh()->department_id);

        // A deleted invoice does not count.
        $this->addInvoice($fixture['project'], 'material')->delete();
        $this->moveToInspection($fixture)->assertStatus(422);
    }

    public function test_the_material_invoice_alone_moves_the_project_to_inspection(): void
    {
        $fixture = $this->fixtureInInstallation();
        $this->addInvoice($fixture['project'], 'material');
        $this->staff($fixture['inspection'], 'INSPECT');

        $this->moveToInspection($fixture)->assertOk()->assertJson(['status' => 200]);

        $this->assertSame($fixture['inspection']->id, (int) $fixture['project']->refresh()->department_id);
    }

    public function test_pto_is_refused_without_the_labor_invoice(): void
    {
        $fixture = $this->fixtureInInspection();
        $this->addInvoice($fixture['project'], 'material');

        $response = $this->moveToPto($fixture)
            ->assertStatus(422)
            ->assertJson(['requires' => 'invoices', 'missing_invoices' => ['Labor']]);

        $this->assertStringContainsString('cannot be moved to PTO until the Labor invoice is created', $response->json('error'));
        $this->assertSame($fixture['inspection']->id, (int) $fixture['project']->refresh()->department_id);
    }

    public function test_the_labor_invoice_moves_the_project_to_pto(): void
    {
        $fixture = $this->fixtureInInspection();
        $this->addInvoice($fixture['project'], 'labor');
        $this->staff($fixture['pto'], 'PTO');

        $this->moveToPto($fixture)->assertOk()->assertJson(['status' => 200]);

        $this->assertSame($fixture['pto']->id, (int) $fixture['project']->refresh()->department_id);
    }

    /** A department needs a manager or the move stops at the assignment. */
    private function staff(Department $department, string $code): void
    {
        $user = User::factory()->create(['user_type_id' => 2]);
        $user->assignRole(Role::firstOrCreate(['name' => 'Manager']));
        Employee::create([
            'name' => $department->name.' Manager',
            'code' => 'EMP-'.$code,
            'email' => strtolower($code).'.manager@example.com',
            'phone' => '555-444-4444',
            'user_id' => $user->id,
        ])->department()->attach($department->id);
    }

    /** The same project, sitting in Inspection with PTO to go to. */
    private function fixtureInInspection(): array
    {
        $fixture = $this->fixtureInInstallation();
        $this->staff($fixture['inspection'], 'INSPECT');

        $pto = Department::create(['id' => 7, 'name' => 'PTO']);
        $ptoLane = SubDepartment::create([
            'id' => 25,
            'department_id' => $pto->id,
            'name' => 'PTO Submitted',
            'show_in_move_list' => 1,
        ]);

        $fixture['project']->update([
            'department_id' => $fixture['inspection']->id,
            'sub_department_id' => $fixture['inspectionLane']->id,
        ]);
        $fixture['task']->update(['status' => 'Completed']);

        $task = Task::create([
            'project_id' => $fixture['project']->id,
            'employee_id' => $fixture['task']->employee_id,
            'department_id' => $fixture['inspection']->id,
            'sub_department_id' => $fixture['inspectionLane']->id,
            'status' => 'In-Progress',
            'user_id' => $fixture['task']->user_id,
        ]);

        return array_merge($fixture, compact('pto', 'ptoLane') + ['task' => $task]);
    }

    private function moveToPto(array $fixture)
    {
        return $this->actingAs($this->superAdmin())->postJson(route('move.project'), [
            'projectId' => $fixture['project']->id,
            'taskId' => $fixture['task']->id,
            'departmentId' => $fixture['pto']->id,
            'subDepartmentId' => $fixture['ptoLane']->id,
        ]);
    }

    public function test_the_invoice_rule_only_applies_to_the_installation_to_inspection_move(): void
    {
        // Permitting -> Installation is not gated on invoices.
        $this->requirePermittingFields(['permitting_approval_date']);
        $fixture = $this->fixture([
            'fire_review_required' => 0,
            'permitting_approval_date' => '2026-07-15',
        ]);

        $this->moveToInstallation($fixture)->assertOk();
    }

    public function test_permitting_no_longer_waits_for_the_hoa_approval_dates(): void
    {
        // The dates are an Installation requirement now, so a Permitting row for
        // them must not exist - and one project with HOA but no dates still leaves.
        $this->requirePermittingFields(['permitting_approval_date']);
        $fixture = $this->fixture([
            'fire_review_required' => 0,
            'permitting_approval_date' => '2026-07-15',
            'hoa' => 'yes',
        ]);

        $this->moveToInstallation($fixture)->assertOk();
    }

    public function test_a_project_with_every_required_field_filled_moves(): void
    {
        $this->requirePermittingFields(['permitting_approval_date', 'fire_review_required']);
        $fixture = $this->fixture([
            'fire_review_required' => 0,
            'permitting_approval_date' => '2026-07-15',
        ]);

        $this->moveToInstallation($fixture)
            ->assertOk()
            ->assertJson(['status' => 200]);

        $this->assertSame(
            $fixture['installation']->id,
            (int) $fixture['project']->refresh()->department_id
        );
    }
}
