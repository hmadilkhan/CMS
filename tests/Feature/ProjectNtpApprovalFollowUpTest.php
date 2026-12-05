<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectDocumentFollowUp;
use App\Models\ProjectZoneMovement;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use App\Models\Zone;
use App\Notifications\ProjectAssignedNotification;
use App\Services\DocumentFollowUpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The NTP approval date is chased, not demanded. Permitting -> Installation used
 * to be refused while the date was missing; the move now goes through and the
 * project waits in Install Pending Document - closed to manual moves - until the
 * funding side files the date from the Zones M1 tab. See docs/follow-ups.md.
 */
class ProjectNtpApprovalFollowUpTest extends TestCase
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
     * A project sitting in Permitting, with Installation staffed so the move can
     * actually complete.
     *
     * @return array{project: Project, permitting: Department, installation: Department, installLane: SubDepartment}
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
        // The MPU chase's parked lane, closed to manual movement.
        SubDepartment::create([
            'id' => 31,
            'department_id' => $installation->id,
            'name' => 'Install Pending Document',
            'show_in_move_list' => 0,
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

        $salesPartner = SalesPartner::create(['name' => 'NTP Sales Partner']);
        $customer = Customer::create([
            'first_name' => 'Ntp',
            'last_name' => 'Customer',
            'street' => '5 Permit Rd',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '555-333-3333',
            'email' => 'ntp.customer@example.com',
            'sales_partner_id' => $salesPartner->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 14,
            'inverter_qty' => 1,
        ]);

        $project = Project::create(array_merge([
            'customer_id' => $customer->id,
            'department_id' => $permitting->id,
            'sub_department_id' => $permittingLane->id,
            'project_name' => 'NTP Gate Project',
            'code' => '9100',
            'budget' => 28000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            // Permitting's own required field, so the move reaches the NTP gate
            // instead of stopping at the required-field check before it.
            'fire_review_required' => 0,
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

    private function moveToInstallation(array $fixture, array $extra = [])
    {
        return $this->actingAs($this->superAdmin())->postJson(route('move.project'), array_merge([
            'projectId' => $fixture['project']->id,
            'taskId' => $fixture['task']->id,
            'departmentId' => $fixture['installation']->id,
            'subDepartmentId' => $fixture['installLane']->id,
        ], $extra));
    }

    /** Out of the parked lane the only way a parked project may still go. */
    private function moveBackToPermitting(array $fixture)
    {
        return $this->actingAs($this->superAdmin())->postJson(route('move.project'), [
            'projectId' => $fixture['project']->id,
            'taskId' => Task::where('project_id', $fixture['project']->id)->latest('id')->value('id'),
            'departmentId' => $fixture['permitting']->id,
            'subDepartmentId' => 1,
        ]);
    }

    /**
     * The funding side, filing the date from the M1 zone tab (where it has
     * lived since 2026-12-04) while the project sits in NTP - the awaited
     * field stays writable from its tab whatever zone the project is in.
     */
    private function fileNtpDateFromTheZone(Project $project, string $date)
    {
        $ntp = Zone::where('slug', 'ntp')->firstOrFail();
        $m1 = Zone::where('slug', 'm1')->firstOrFail();
        $project->forceFill(['zone_id' => $ntp->id, 'zone_entered_at' => now()])->save();

        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Funding Manager']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View Zones', 'guard_name' => 'web']));
        $user->assignRole($role);

        return $this->actingAs($user)->postJson(route('zones.fields'), [
            'project_id' => $project->id,
            'zone_id' => $m1->id,
            'ntp_approval_date' => $date,
        ]);
    }

    public function test_the_date_can_be_filed_while_the_project_sits_in_an_earlier_zone(): void
    {
        $fixture = $this->fixture();
        $this->moveToInstallation($fixture)->assertOk();

        // The funding side has not advanced this project: it is still in Pre NTP,
        // which is where most parked projects actually are.
        $project = $fixture['project']->refresh();
        $preNtp = Zone::where('slug', 'pre_ntp')->firstOrFail();
        $project->forceFill(['zone_id' => $preNtp->id, 'zone_entered_at' => now()])->save();

        $m1 = Zone::where('slug', 'm1')->firstOrFail();
        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Funding Manager']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View Zones', 'guard_name' => 'web']));
        $user->assignRole($role);

        $this->actingAs($user)->postJson(route('zones.fields'), [
            'project_id' => $project->id,
            'zone_id' => $m1->id,
            'ntp_approval_date' => '2026-08-20',
        ])->assertOk();

        $this->assertSame(12, (int) $fixture['project']->refresh()->sub_department_id);
    }

    public function test_the_move_goes_through_and_parks_the_project_instead_of_being_refused(): void
    {
        $fixture = $this->fixture();

        $this->moveToInstallation($fixture)
            ->assertOk()
            ->assertJson(['status' => 200]);

        $project = $fixture['project']->refresh();

        $this->assertSame($fixture['installation']->id, (int) $project->department_id);
        $this->assertSame(31, (int) $project->sub_department_id, 'The project should be waiting in Install Pending Document.');
        $this->assertTrue(
            ProjectDocumentFollowUp::pending()
                ->where('project_id', $project->id)
                ->where('type', DocumentFollowUpService::TYPE_NTP_APPROVAL)
                ->exists()
        );
    }

    public function test_a_parked_project_cannot_be_moved_forward_by_hand(): void
    {
        $fixture = $this->fixture();
        $this->moveToInstallation($fixture)->assertOk();

        $inspection = Department::create(['id' => 6, 'name' => 'Inspection']);
        $inspectionLane = SubDepartment::create([
            'id' => 16,
            'department_id' => $inspection->id,
            'name' => 'Inspection Not Scheduled',
            'show_in_move_list' => 1,
        ]);

        $task = Task::where('project_id', $fixture['project']->id)->latest('id')->firstOrFail();

        $this->actingAs($this->superAdmin())->postJson(route('move.project'), [
            'projectId' => $fixture['project']->id,
            'taskId' => $task->id,
            'departmentId' => $inspection->id,
            'subDepartmentId' => $inspectionLane->id,
        ])->assertStatus(422);

        $this->assertSame(31, (int) $fixture['project']->refresh()->sub_department_id);
    }

    public function test_a_parked_project_can_be_moved_back_to_an_earlier_department(): void
    {
        $fixture = $this->fixture();
        $this->moveToInstallation($fixture)->assertOk();

        // Backwards is the one way out of a parked lane that is not the
        // paperwork arriving: the work that has to happen before the date can be
        // filed belongs to Permitting.
        $this->moveBackToPermitting($fixture)->assertOk();

        $project = $fixture['project']->refresh();
        $this->assertSame($fixture['permitting']->id, (int) $project->department_id);
        $this->assertSame(1, (int) $project->sub_department_id);
    }

    public function test_moving_back_cancels_the_chase_that_was_holding_the_project(): void
    {
        $fixture = $this->fixture();
        $this->moveToInstallation($fixture)->assertOk();

        $chase = ProjectDocumentFollowUp::where('project_id', $fixture['project']->id)
            ->where('type', DocumentFollowUpService::TYPE_NTP_APPROVAL)
            ->firstOrFail();
        $this->assertSame(ProjectDocumentFollowUp::STATUS_PENDING, $chase->status);

        $this->moveBackToPermitting($fixture)->assertOk();

        $chase->refresh();
        $this->assertSame(ProjectDocumentFollowUp::STATUS_RESOLVED, $chase->status);
        $this->assertSame(ProjectDocumentFollowUp::REASON_MOVED_BACK, $chase->resolved_reason);
        $this->assertNotNull($chase->resolved_at);
    }

    public function test_the_chase_starts_again_from_scratch_when_the_project_comes_forward(): void
    {
        $fixture = $this->fixture();
        $this->moveToInstallation($fixture)->assertOk();

        $firstChaseId = ProjectDocumentFollowUp::where('project_id', $fixture['project']->id)
            ->where('type', DocumentFollowUpService::TYPE_NTP_APPROVAL)
            ->value('id');

        $this->moveBackToPermitting($fixture)->assertOk();

        // The date is still missing, so coming forward parks the project again -
        // on a NEW chase with its own clock, not the one that was cancelled.
        $this->moveToInstallation($fixture, [
            'taskId' => Task::where('project_id', $fixture['project']->id)->latest('id')->value('id'),
        ])->assertOk();

        $this->assertSame(31, (int) $fixture['project']->refresh()->sub_department_id);

        $pending = ProjectDocumentFollowUp::where('project_id', $fixture['project']->id)
            ->where('type', DocumentFollowUpService::TYPE_NTP_APPROVAL)
            ->where('status', ProjectDocumentFollowUp::STATUS_PENDING)
            ->firstOrFail();

        $this->assertNotSame((int) $firstChaseId, (int) $pending->id);
    }

    public function test_a_chase_that_opens_on_its_field_parks_again_after_a_move_back(): void
    {
        // The MPU chase opens from its department field, not at the move, so
        // nothing re-opened it after a move back cancelled it: coming forward
        // again walked straight past the lock into Install Not Scheduled.
        $fixture = $this->fixture(['mpu_required' => 'yes', 'ntp_approval_date' => '2026-07-01']);
        app(DocumentFollowUpService::class)->sync($fixture['project']->refresh());

        $this->moveToInstallation($fixture)->assertOk();
        $this->assertSame(31, (int) $fixture['project']->refresh()->sub_department_id);

        $this->moveBackToPermitting($fixture)->assertOk();
        $this->assertFalse(
            ProjectDocumentFollowUp::pending()->where('project_id', $fixture['project']->id)->exists()
        );

        // The meter spot result is still missing, so the move forward is held again.
        $this->moveToInstallation($fixture, [
            'taskId' => Task::where('project_id', $fixture['project']->id)->latest('id')->value('id'),
        ])->assertOk();

        $this->assertSame(31, (int) $fixture['project']->refresh()->sub_department_id);
        $this->assertSame(
            2,
            ProjectDocumentFollowUp::where('project_id', $fixture['project']->id)
                ->where('type', DocumentFollowUpService::TYPE_MPU)
                ->count()
        );
    }

    public function test_skipping_permitting_on_the_way_to_installation_still_parks_the_project(): void
    {
        // Moved back to Engineering, then straight on to Installation: only the
        // exact Permitting -> Installation pair used to be intercepted, so this
        // route walked past the lock (Jose Jaimes).
        $fixture = $this->fixture();
        $engineering = Department::create(['id' => 3, 'name' => 'Engineering']);
        SubDepartment::create([
            'id' => 5,
            'department_id' => $engineering->id,
            'name' => 'Engineering Lane',
            'show_in_move_list' => 1,
        ]);
        $fixture['project']->forceFill(['department_id' => $engineering->id, 'sub_department_id' => 5])->save();
        $fixture['task']->forceFill(['department_id' => $engineering->id, 'sub_department_id' => 5])->save();

        $this->moveToInstallation($fixture)->assertOk();

        $this->assertSame(31, (int) $fixture['project']->refresh()->sub_department_id);
        $this->assertTrue(
            ProjectDocumentFollowUp::pending()
                ->where('project_id', $fixture['project']->id)
                ->where('type', DocumentFollowUpService::TYPE_NTP_APPROVAL)
                ->exists()
        );
    }

    public function test_coming_back_into_installation_from_a_later_department_is_not_intercepted(): void
    {
        $fixture = $this->fixture();
        $inspection = Department::create(['id' => 6, 'name' => 'Inspection']);
        $fixture['project']->forceFill(['department_id' => $inspection->id])->save();

        $this->assertFalse(app(DocumentFollowUpService::class)->interceptsMove(
            $fixture['project']->refresh(),
            $fixture['installation']->id,
            DocumentFollowUpService::TYPE_NTP_APPROVAL
        ));
    }

    public function test_a_closed_lane_is_never_a_destination_even_moving_backwards(): void
    {
        $fixture = $this->fixture();
        $this->moveToInstallation($fixture)->assertOk();

        $closedPermittingLane = SubDepartment::create([
            'id' => 40,
            'department_id' => $fixture['permitting']->id,
            'name' => 'Permitting Pending Document',
            'show_in_move_list' => 0,
        ]);

        $this->actingAs($this->superAdmin())->postJson(route('move.project'), [
            'projectId' => $fixture['project']->id,
            'taskId' => Task::where('project_id', $fixture['project']->id)->latest('id')->value('id'),
            'departmentId' => $fixture['permitting']->id,
            'subDepartmentId' => $closedPermittingLane->id,
        ])->assertStatus(422);

        $this->assertSame(31, (int) $fixture['project']->refresh()->sub_department_id);
    }

    public function test_moving_back_tells_the_receiving_department_as_any_other_move_does(): void
    {
        $fixture = $this->fixture();
        $this->moveToInstallation($fixture)->assertOk();

        // The move that PARKS a project is the only one that stays quiet. Moving
        // back is an ordinary hand-over, so the department taking the project on
        // is told, exactly as it would be for any other backward move.
        Notification::fake();
        $this->moveBackToPermitting($fixture)->assertOk();

        Notification::assertSentTo(
            User::whereHas('employee', fn ($q) => $q->where('code', 'EMP-PERMIT'))->firstOrFail(),
            ProjectAssignedNotification::class
        );
    }

    public function test_filing_the_date_from_the_zone_releases_the_project(): void
    {
        $fixture = $this->fixture();
        $this->moveToInstallation($fixture)->assertOk();

        $this->fileNtpDateFromTheZone($fixture['project']->refresh(), '2026-08-20')
            ->assertOk()
            ->assertJson(['status' => 200]);

        $project = $fixture['project']->refresh();

        $this->assertSame('2026-08-20', substr((string) $project->ntp_approval_date, 0, 10));
        $this->assertSame(12, (int) $project->sub_department_id, 'The project should be back in Install Not Scheduled.');
        $this->assertFalse(
            ProjectDocumentFollowUp::pending()
                ->where('project_id', $project->id)
                ->where('type', DocumentFollowUpService::TYPE_NTP_APPROVAL)
                ->exists()
        );
    }

    public function test_the_new_task_follows_the_project_out_of_the_parked_lane(): void
    {
        $fixture = $this->fixture();
        $this->moveToInstallation($fixture)->assertOk();
        $this->fileNtpDateFromTheZone($fixture['project']->refresh(), '2026-08-20')->assertOk();

        $task = Task::where('project_id', $fixture['project']->id)
            ->whereIn('status', ['In-Progress', 'Hold'])
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(12, (int) $task->sub_department_id);
    }

    public function test_a_project_that_already_has_the_date_is_not_parked(): void
    {
        $fixture = $this->fixture(['ntp_approval_date' => '2026-07-01']);

        $this->moveToInstallation($fixture)
            ->assertOk()
            ->assertJson(['status' => 200]);

        $project = $fixture['project']->refresh();

        $this->assertSame($fixture['installation']->id, (int) $project->department_id);
        $this->assertSame($fixture['installLane']->id, (int) $project->sub_department_id);
        $this->assertSame(
            0,
            ProjectDocumentFollowUp::where('project_id', $project->id)
                ->where('type', DocumentFollowUpService::TYPE_NTP_APPROVAL)
                ->count()
        );
    }

    public function test_other_moves_do_not_open_the_chase(): void
    {
        $fixture = $this->fixture();

        $otherLane = SubDepartment::create([
            'id' => 2,
            'department_id' => $fixture['permitting']->id,
            'name' => 'Permit Approved',
            'show_in_move_list' => 1,
        ]);

        $this->actingAs($this->superAdmin())->postJson(route('move.project'), [
            'projectId' => $fixture['project']->id,
            'taskId' => $fixture['task']->id,
            'departmentId' => $fixture['permitting']->id,
            'subDepartmentId' => $otherLane->id,
        ])->assertOk()->assertJson(['status' => 200]);

        $this->assertSame(
            0,
            ProjectDocumentFollowUp::where('project_id', $fixture['project']->id)->count()
        );
    }

    public function test_the_ntp_date_alone_does_not_release_a_project_the_mpu_chase_is_also_holding(): void
    {
        // Both chases park in Install Pending Document, and both are owed.
        $fixture = $this->fixture(['mpu_required' => 'yes']);

        $this->moveToInstallation($fixture)->assertOk();

        $project = $fixture['project']->refresh();
        $this->assertSame(31, (int) $project->sub_department_id);

        $this->fileNtpDateFromTheZone($project, '2026-08-20')->assertOk();

        // The meter spot result is still missing, so the lane still holds it.
        $project = $fixture['project']->refresh();
        $this->assertSame(31, (int) $project->sub_department_id);
        $this->assertTrue(
            ProjectDocumentFollowUp::pending()
                ->where('project_id', $project->id)
                ->where('type', DocumentFollowUpService::TYPE_MPU)
                ->exists()
        );

        // Answering the meter spot result too lets it out.
        $project->forceFill(['meter_spot_result' => 'same'])->save();
        app(DocumentFollowUpService::class)->sync($project->refresh());

        $this->assertSame(12, (int) $fixture['project']->refresh()->sub_department_id);
    }

    /*
     * Parking never moves a zone. Until 2026-12-06 it lifted the project to NTP;
     * the client wants Pre NTP to be the only automatic zone, and the date is
     * filed from the M1 tab whatever zone the project is in.
     */
    public function test_parking_leaves_a_pre_ntp_project_in_pre_ntp(): void
    {
        $fixture = $this->fixture();

        $preNtp = Zone::where('slug', 'pre_ntp')->firstOrFail();
        $fixture['project']->forceFill(['zone_id' => $preNtp->id, 'zone_entered_at' => now()])->save();

        $this->moveToInstallation($fixture)->assertOk();

        $this->assertSame('Pre NTP', $fixture['project']->refresh()->zone?->name);
        $this->assertSame(0, ProjectZoneMovement::where('project_id', $fixture['project']->id)->count());
    }

    public function test_parking_does_not_put_a_project_with_no_zone_on_the_board(): void
    {
        $fixture = $this->fixture();

        $fixture['project']->forceFill(['zone_id' => null, 'zone_entered_at' => null])->save();

        $this->moveToInstallation($fixture)->assertOk();

        $this->assertNull($fixture['project']->refresh()->zone_id);
    }

    public function test_a_zone_field_nothing_is_waiting_on_is_still_read_only_from_another_zone(): void
    {
        // Date already on file, so no chase opens and nothing is owed.
        $fixture = $this->fixture(['ntp_approval_date' => '2026-07-01']);
        $this->moveToInstallation($fixture)->assertOk();

        $project = $fixture['project']->refresh();
        $preNtp = Zone::where('slug', 'pre_ntp')->firstOrFail();
        $project->forceFill(['zone_id' => $preNtp->id, 'zone_entered_at' => now()])->save();

        $m1 = Zone::where('slug', 'm1')->firstOrFail();
        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Funding Manager']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View Zones', 'guard_name' => 'web']));
        $user->assignRole($role);

        $this->actingAs($user)->postJson(route('zones.fields'), [
            'project_id' => $project->id,
            'zone_id' => $m1->id,
            'ntp_approval_date' => '2026-09-09',
        ])->assertStatus(422);

        $this->assertSame('2026-07-01', substr((string) $project->refresh()->ntp_approval_date, 0, 10));
    }
}
