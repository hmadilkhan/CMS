<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Department;
use App\Models\Project;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use App\Services\AiTextToSqlService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * New Construction is a flag on the project (projects.is_adu); the lanes that
 * used to hold those jobs are retired by projects:retire-new-construction-lanes.
 */
class RetireNewConstructionLanesTest extends TestCase
{
    use RefreshDatabase;

    private Department $installation;

    private SubDepartment $pendingDocument;

    private SubDepartment $notScheduled;

    private SubDepartment $scheduled;

    private SubDepartment $newConstruction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->installation = Department::create(['id' => 5, 'name' => 'Installation']);
        // A closed lane with the lowest order: never the target.
        $this->pendingDocument = SubDepartment::create(['department_id' => 5, 'name' => 'Install Pending Document', 'order' => 0, 'show_in_move_list' => false]);
        $this->scheduled = SubDepartment::create(['department_id' => 5, 'name' => 'Install Scheduled', 'order' => 2]);
        $this->notScheduled = SubDepartment::create(['department_id' => 5, 'name' => 'Install Not Scheduled', 'order' => 1]);
        $this->newConstruction = SubDepartment::create(['department_id' => 5, 'name' => SubDepartment::NEW_CONSTRUCTION, 'order' => 6]);
    }

    private function projectInNewConstruction(string $code, int $flag): array
    {
        $customer = Customer::create(['first_name' => 'Nc', 'last_name' => $code, 'is_adu' => $flag]);
        $project = Project::create([
            'customer_id' => $customer->id,
            'project_name' => 'Nc-'.$code,
            'code' => $code,
            'department_id' => 5,
            'sub_department_id' => $this->newConstruction->id,
            'is_adu' => $flag,
        ]);
        $old = Task::create(['project_id' => $project->id, 'employee_id' => 1, 'department_id' => 5, 'sub_department_id' => $this->newConstruction->id, 'status' => 'Completed']);
        $current = Task::create(['project_id' => $project->id, 'employee_id' => 1, 'department_id' => 5, 'sub_department_id' => $this->newConstruction->id, 'status' => 'In-Progress']);

        return [$project, $old, $current];
    }

    public function test_first_open_lane_skips_closed_and_new_construction_lanes(): void
    {
        $this->assertSame($this->notScheduled->id, SubDepartment::firstOpenLane(5)->id);
    }

    public function test_dry_run_changes_nothing(): void
    {
        [$project] = $this->projectInNewConstruction('2001', 1);

        $this->artisan('projects:retire-new-construction-lanes', ['--dry-run' => true])
            ->expectsOutputToContain('Would move 1 project(s)')
            ->assertSuccessful();

        $this->assertSame($this->newConstruction->id, $project->fresh()->sub_department_id);
        $this->assertTrue($this->newConstruction->fresh()->is_active);
    }

    public function test_projects_move_to_the_first_open_lane_and_the_lane_is_switched_off(): void
    {
        [$flagged, $old, $current] = $this->projectInNewConstruction('2001', 1);
        [$unflagged] = $this->projectInNewConstruction('2002', 0);

        $this->artisan('projects:retire-new-construction-lanes')
            ->expectsOutputToContain('#2002 Nc-2002 was in a New Construction lane but its New Construction flag is not set')
            ->assertSuccessful();

        $this->assertSame($this->notScheduled->id, $flagged->fresh()->sub_department_id);
        $this->assertSame($this->notScheduled->id, $unflagged->fresh()->sub_department_id);
        // Only the task it is in now follows; older rows are its history.
        $this->assertSame($this->notScheduled->id, $current->fresh()->sub_department_id);
        $this->assertSame($this->newConstruction->id, $old->fresh()->sub_department_id);
        // The flag is not touched either way.
        $this->assertSame(1, (int) $flagged->fresh()->is_adu);
        $this->assertSame(0, (int) $unflagged->fresh()->is_adu);
        // Switched off, not deleted.
        $lane = SubDepartment::find($this->newConstruction->id);
        $this->assertNotNull($lane);
        $this->assertFalse($lane->is_active);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $flagged->id, 'subject_type' => Project::class]);

        // Gone from the board and every move list.
        $this->assertFalse(SubDepartment::active()->whereKey($lane->id)->exists());
        $this->assertFalse(SubDepartment::selectableForMove()->whereKey($lane->id)->exists());

        // A second run has nothing left to move.
        $this->artisan('projects:retire-new-construction-lanes')
            ->expectsOutputToContain('Moved 0 project(s)')
            ->assertSuccessful();
    }

    public function test_a_department_without_an_open_lane_stops_the_whole_run(): void
    {
        [$project] = $this->projectInNewConstruction('2001', 1);
        Department::create(['id' => 9, 'name' => 'Empty']);
        SubDepartment::create(['department_id' => 9, 'name' => SubDepartment::NEW_CONSTRUCTION]);

        $this->artisan('projects:retire-new-construction-lanes')->assertFailed();

        $this->assertSame($this->newConstruction->id, $project->fresh()->sub_department_id);
        $this->assertTrue($this->newConstruction->fresh()->is_active);
    }

    public function test_the_operations_list_marks_a_switched_off_lane(): void
    {
        UserType::firstOrCreate(['name' => 'Admin']);
        $admin = User::factory()->create(['user_type_id' => 1]);
        Role::firstOrCreate(['name' => 'Super Admin']);
        $admin->assignRole('Super Admin');

        $this->actingAs($admin)->get(route('sub.departments.list'))
            ->assertOk()
            ->assertDontSee('Switched off');

        $this->newConstruction->update(['is_active' => false]);

        $this->actingAs($admin)->get(route('sub.departments.list'))
            ->assertOk()
            ->assertSee('Switched off');
    }

    public function test_the_assistant_is_not_offered_a_switched_off_lane(): void
    {
        $this->newConstruction->update(['is_active' => false]);
        Cache::flush();

        $grounding = (new \ReflectionMethod(AiTextToSqlService::class, 'domainGrounding'))
            ->invoke(app(AiTextToSqlService::class));

        $lanes = collect(explode("\n", $grounding))->first(fn ($line) => str_starts_with($line, '- sub_departments.name values:'));
        $this->assertNotNull($lanes);
        $this->assertStringContainsString('Install Not Scheduled', $lanes);
        $this->assertStringNotContainsString(SubDepartment::NEW_CONSTRUCTION, $lanes);
        $this->assertStringContainsString('projects.is_adu = 1', $grounding);
    }
}
