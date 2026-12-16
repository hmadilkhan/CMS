<?php

namespace Tests\Feature;

use App\Http\Controllers\ProjectController;
use App\Livewire\Project\ProjectFields\EditFields;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The PTO department's Pre-Inspection lane (client, 2026-12-15).
 *
 * A project shows in it from the moment its Solar Install Date is entered until
 * BOTH PTO fields, MSA Request Date and MSA Request Number, are filled. No
 * project sits in the lane: it is filled by ProjectController::ghostProjects()
 * through Project::scopeInPreInspectionLane(). Only projects whose install date
 * is entered from this release on (stamped pre_inspection_lane_at); older
 * projects stay off it. In-Progress and Hold show, Cancelled / Archived do not,
 * and a project that moved on to PTO or past it stays until the MSA is filed.
 */
class PreInspectionLaneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();

        foreach ([5 => 'Installation', 7 => 'PTO', 9 => 'Archived', 10 => 'Activation'] as $id => $name) {
            Department::firstOrCreate(['id' => $id], ['name' => $name]);
            SubDepartment::firstOrCreate(['id' => 100 + $id], ['name' => $name.' New', 'department_id' => $id]);
        }
        SubDepartment::firstOrCreate(['id' => 21], ['name' => 'Pre-Inspection', 'department_id' => 7]);
    }

    private function superAdmin(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);

        $user = User::factory()->create(['user_type_id' => 1]);
        $user->syncRoles([Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web'])]);

        return $user->fresh();
    }

    private function project(string $name, int $departmentId = 5, array $attributes = [], string $status = 'In-Progress'): Project
    {
        $customer = Customer::create([
            'first_name' => $name,
            'last_name' => 'Owner',
            'sold_date' => now()->subMonth()->toDateString(),
            'sales_partner_id' => SalesPartner::firstOrCreate(['name' => 'Lane Partner'])->id,
        ]);

        CustomerFinance::create([
            'customer_id' => $customer->id,
            'finance_option_id' => FinanceOption::firstOrCreate(['name' => 'Cash'], ['loan_id' => 0, 'holdback' => 0, 'dollar_watt_value' => 0, 'pto_restriction' => 0, 'no_of_days' => 0])->id,
            'contract_amount' => 30000, 'redline_costs' => 20000, 'adders' => 0, 'commission' => 2000,
            'dealer_fee' => 0, 'dealer_fee_amount' => 0,
        ]);

        $project = Project::create(array_merge([
            'customer_id' => $customer->id,
            'department_id' => $departmentId,
            'sub_department_id' => 100 + $departmentId,
            'project_name' => $name.' Project',
            'code' => (string) random_int(10000, 99999),
        ], $attributes));

        $employee = Employee::create(['name' => 'Emp '.$name, 'code' => 'E-'.$name, 'email' => strtolower($name).'@example.com', 'phone' => '555']);
        Task::create([
            'project_id' => $project->id,
            'employee_id' => $employee->id,
            'department_id' => $departmentId,
            'sub_department_id' => 100 + $departmentId,
            'status' => $status,
        ]);

        return $project;
    }

    /** A project already on the lane: install date entered, MSA request open. */
    private function onLane(string $name, int $departmentId = 5, array $attributes = [], string $status = 'In-Progress'): Project
    {
        return $this->project($name, $departmentId, array_merge([
            'solar_install_date' => now()->toDateString(),
            'pre_inspection_lane_at' => now(),
        ], $attributes), $status);
    }

    private function lane(): array
    {
        return app(ProjectController::class)->ghostProjects(new Request([]))
            ->pluck('project_name')->sort()->values()->all();
    }

    private function fields(User $user, Project $project, string $ghost = '', ?int $departmentId = null)
    {
        return Livewire::actingAs($user)->test(EditFields::class, [
            'project' => $project,
            'departmentId' => $departmentId ?? $project->department_id,
            'ghost' => $ghost,
        ]);
    }

    public function test_entering_the_solar_install_date_puts_the_project_on_the_lane(): void
    {
        $admin = $this->superAdmin();
        $project = $this->project('Fresh');
        $this->assertSame([], $this->lane());

        $this->fields($admin, $project)
            ->set('solar_install_date', '2026-12-15')
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success');

        $this->assertNotNull($project->fresh()->pre_inspection_lane_at);
        $this->assertSame(['Fresh Project'], $this->lane());
    }

    public function test_a_project_whose_install_date_was_on_file_before_stays_off_the_lane(): void
    {
        $admin = $this->superAdmin();
        // Install date filed before this release: never stamped.
        $project = $this->project('Old', attributes: ['solar_install_date' => '2026-10-01']);

        // Saving Installation's form again (or changing the date) does not stamp it.
        $this->fields($admin, $project)
            ->set('solar_install_date', '2026-10-05')
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success');

        $this->assertNull($project->fresh()->pre_inspection_lane_at);
        $this->assertSame([], $this->lane());
    }

    public function test_the_project_leaves_the_lane_only_when_both_msa_fields_are_filled(): void
    {
        $this->onLane('Dateonly', attributes: ['msa_request_date' => '2026-12-15']);
        $this->onLane('Numberonly', attributes: ['msa_request_number' => 'MSA-1']);
        $this->onLane('Blanknumber', attributes: ['msa_request_date' => '2026-12-15', 'msa_request_number' => '   ']);
        $this->onLane('Done', attributes: ['msa_request_date' => '2026-12-15', 'msa_request_number' => 'MSA-2']);

        $this->assertSame(['Blanknumber Project', 'Dateonly Project', 'Numberonly Project'], $this->lane());
    }

    public function test_hold_shows_cancelled_and_archived_do_not(): void
    {
        $this->onLane('Working');
        $this->onLane('Waiting', status: 'Hold');
        $this->onLane('Stopped', status: 'Cancelled');
        $this->onLane('Filed', departmentId: 9);

        $this->assertSame(['Waiting Project', 'Working Project'], $this->lane());
    }

    public function test_a_project_past_pto_stays_until_its_msa_is_filed(): void
    {
        $this->onLane('Activated', departmentId: 10);

        $this->assertSame(['Activated Project'], $this->lane());
    }

    public function test_the_ghost_cards_pto_tab_files_the_msa_request_and_releases_the_project(): void
    {
        $admin = $this->superAdmin();
        $project = $this->onLane('Ghostcard');

        $form = $this->fields($admin, $project, 'ghost', 7)
            ->assertSet('departmentId', 7)
            ->assertSee('MSA Request Date')
            ->assertSee('MSA Request Number')
            // The project is in Installation: its form is not on this tab.
            ->assertDontSee('Solar Install Date');

        // One field filled: still on the lane.
        $form->set('msa_request_date', '2026-12-15')
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success');
        $this->assertSame(['Ghostcard Project'], $this->lane());

        // Both filled: off the lane. The PTO dates are not written from here
        // while the project is not in PTO, even if the browser sends them.
        $form->set('msa_request_number', ' MSA-778 ')
            ->set('pto_approval_date', '2026-12-15')
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success');

        $fresh = $project->fresh();
        $this->assertSame('MSA-778', $fresh->msa_request_number);
        $this->assertNull($fresh->pto_approval_date);
        $this->assertNotNull($fresh->solar_install_date);
        $this->assertSame([], $this->lane());
    }

    public function test_in_pto_the_form_saves_the_pto_dates_and_the_msa_request_together(): void
    {
        $admin = $this->superAdmin();
        $project = $this->onLane('Inpto', departmentId: 7);

        $this->fields($admin, $project)
            ->set('pto_submission_date', '2026-12-14')
            ->set('msa_request_date', '2026-12-15')
            ->set('msa_request_number', 'MSA-9')
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success');

        $fresh = $project->fresh();
        $this->assertStringStartsWith('2026-12-14', (string) $fresh->pto_submission_date);
        $this->assertSame('MSA-9', $fresh->msa_request_number);
        $this->assertSame([], $this->lane());
    }

    public function test_outside_the_ghost_lane_the_form_is_still_the_current_department(): void
    {
        $admin = $this->superAdmin();
        $project = $this->project('Normal');

        // The PTO tab of an ordinary project page never mounts the edit form,
        // but if it did, it is the project's own department, as before.
        $this->fields($admin, $project, '', 7)->assertSet('departmentId', 5);
    }

    /**
     * Client, 2026-12-16: "I cannot edit the MSA fields". The PTO form opened
     * only when the URL carried "/ghost"; the same project is also a card in
     * its own Installation lane, and search / dashboard / email links have no
     * "/ghost" - from all of those the MSA fields were read-only.
     */
    public function test_a_project_on_the_lane_files_its_msa_from_any_link_to_its_page(): void
    {
        $admin = $this->superAdmin();
        $project = $this->onLane('Plainlink');

        $this->fields($admin, $project, '', 7)
            ->assertSet('departmentId', 7)
            ->set('msa_request_date', '2026-12-16')
            ->set('msa_request_number', 'MSA-901')
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success');

        $fresh = $project->fresh();
        $this->assertSame('MSA-901', $fresh->msa_request_number);
        $this->assertSame([], $this->lane());
    }

    public function test_the_pto_tab_shows_the_msa_form_on_the_lane_and_read_only_off_it(): void
    {
        $admin = $this->superAdmin();
        $onLane = $this->onLane('Tabon');
        $offLane = $this->project('Taboff');

        $tab = fn (Project $project, string $ghost) => Livewire::actingAs($admin)->test(\App\Livewire\Project\ProjectFields::class, [
            'project' => $project, 'taskId' => 1, 'departmentId' => 7,
            'projectDepartmentId' => $project->department_id, 'ghost' => $ghost, 'viewSource' => 'crm',
        ])->html();

        $this->assertStringContainsString('wire:model="msa_request_date"', $tab($onLane, ''));
        $this->assertStringContainsString('wire:model="msa_request_date"', $tab($onLane, 'ghost'));
        // Not on the lane and not in PTO: the PTO tab stays read-only.
        $this->assertStringNotContainsString('wire:model="msa_request_date"', $tab($offLane, ''));
    }

}
