<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Department;
use App\Models\Project;
use App\Models\ProjectZoneMovement;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\Zone;
use App\Services\ZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The one-off catch-up that puts the existing backlog on the funding board.
 *
 * Two things it must never do: overrule a placement the Funding Manager made
 * by hand, and change how projects are enrolled from now on.
 */
class ZoneBackfillTest extends TestCase
{
    use RefreshDatabase;

    private function departments(): void
    {
        foreach ([
            1 => 'Deal Review',
            2 => 'Site Survey',
            3 => 'Engineering',
            4 => 'Permitting',
            5 => 'Installation',
            6 => 'Inspection',
            7 => 'PTO',
            8 => 'Certificate of Completion',
            9 => 'Archive',
        ] as $id => $name) {
            Department::firstOrCreate(['id' => $id], ['name' => $name]);
        }

        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 1, 'name' => 'New Deals']);
    }

    private function project(int $departmentId, ?string $taskCreatedAt = null): Project
    {
        $customer = Customer::create(['first_name' => 'Dept '.$departmentId, 'last_name' => 'Doe']);

        $project = Project::create([
            'customer_id' => $customer->id,
            'department_id' => $departmentId,
            'sub_department_id' => 1,
            'project_name' => 'Project in '.$departmentId,
            'code' => 'P-'.$departmentId.random_int(100, 999),
        ]);

        Task::create([
            'project_id' => $project->id,
            'department_id' => $departmentId,
            'sub_department_id' => 1,
            'status' => 'In-Progress',
            'created_at' => $taskCreatedAt ?? now(),
        ]);

        return $project;
    }

    private function zoneOf(Project $project): ?string
    {
        return $project->fresh()->zone?->name;
    }

    public function test_every_active_project_lands_in_the_zone_its_department_says(): void
    {
        $this->departments();

        $dealReview = $this->project(1);
        $siteSurvey = $this->project(2);
        $engineering = $this->project(3);
        $permitting = $this->project(4);
        $installation = $this->project(5);
        $inspection = $this->project(6);
        $pto = $this->project(7);
        $completion = $this->project(8);

        $this->artisan('zones:backfill')->assertSuccessful();

        $this->assertSame('Pre NTP', $this->zoneOf($dealReview));
        $this->assertSame('NTP', $this->zoneOf($siteSurvey));
        $this->assertSame('NTP', $this->zoneOf($engineering));
        $this->assertSame('NTP', $this->zoneOf($permitting));
        $this->assertSame('M1', $this->zoneOf($installation));
        $this->assertSame('M1', $this->zoneOf($inspection));
        $this->assertSame('M2', $this->zoneOf($pto));
        $this->assertSame('M2', $this->zoneOf($completion));
    }

    public function test_an_archived_project_is_left_off_the_board(): void
    {
        $this->departments();

        $archived = $this->project(9);

        $this->artisan('zones:backfill')->assertSuccessful();

        $this->assertNull($archived->fresh()->zone_id);
    }

    public function test_a_placement_the_funding_manager_made_is_never_overruled(): void
    {
        $this->departments();

        $project = $this->project(5);          // Installation, so the catch-up would say M1
        $zones = app(ZoneService::class);
        $zones->move($project, $zones->zoneBySlug('m2')->id, 'Funded early.');

        $this->artisan('zones:backfill')->assertSuccessful();

        $this->assertSame('M2', $this->zoneOf($project));
    }

    public function test_the_dry_run_writes_nothing(): void
    {
        $this->departments();

        $project = $this->project(4);

        $this->artisan('zones:backfill', ['--dry-run' => true])->assertSuccessful();

        $this->assertNull($project->fresh()->zone_id);
    }

    public function test_running_it_twice_places_nothing_the_second_time(): void
    {
        $this->departments();

        $project = $this->project(6);

        $this->artisan('zones:backfill')->assertSuccessful();
        $this->artisan('zones:backfill')->assertSuccessful();

        $this->assertSame(1, ProjectZoneMovement::where('project_id', $project->id)->count());
    }

    public function test_the_zone_clock_starts_when_the_project_reached_its_stage(): void
    {
        $this->departments();

        $project = $this->project(5, now()->subDays(40)->toDateTimeString());

        $this->artisan('zones:backfill')->assertSuccessful();

        $this->assertSame(40, app(ZoneService::class)->daysInZone($project->fresh()));
    }

    public function test_the_history_records_it_as_an_automatic_move(): void
    {
        $this->departments();

        $project = $this->project(7);

        $this->artisan('zones:backfill')->assertSuccessful();

        $movement = ProjectZoneMovement::where('project_id', $project->id)->firstOrFail();

        $this->assertTrue((bool) $movement->is_auto);
        $this->assertNull($movement->user_id);
        $this->assertNull($movement->from_zone_id);
    }

    public function test_new_projects_follow_the_entry_rule_not_the_catch_up_mapping(): void
    {
        $this->departments();

        $zones = app(ZoneService::class);

        // Deal Review no longer enrols anything ...
        $project = $this->project(1);
        $zones->handleDepartmentArrival($project, 1);
        $this->assertNull($project->fresh()->zone_id);

        // ... Engineering -> Permitting enrols at Pre NTP, not at the NTP the
        // catch-up mapping gives Permitting: that only runs from the command.
        $permitting = $this->project(4);
        $zones->handleDepartmentArrival($permitting, 4, 3);
        $this->assertSame('Pre NTP', $this->zoneOf($permitting));
    }

    /*
     | zones:remove-before-engineering - the one-off cleanup after the entry
     | moved to Engineering -> Permitting.
     */

    private function taskIn(Project $project, int $departmentId): void
    {
        Task::create([
            'project_id' => $project->id,
            'department_id' => $departmentId,
            'sub_department_id' => 1,
            'status' => 'Completed',
        ]);
    }

    public function test_the_cleanup_removes_only_projects_that_never_passed_engineering(): void
    {
        $this->departments();
        $zones = app(ZoneService::class);
        // Put on the board early by the old rules, never past Engineering.
        $early = $this->project(3);
        $zones->enroll($early);
        $zones->move($early->refresh(), (int) Zone::where('slug', 'ntp')->value('id'));

        // Was in Permitting, came back to Engineering: stays.
        $cameBack = $this->project(3);
        $this->taskIn($cameBack, 4);
        $zones->enroll($cameBack);

        // Archived in operations once, never past Engineering: still removed.
        $archivedOnce = $this->project(2);
        $this->taskIn($archivedOnce, 9);
        $zones->enroll($archivedOnce);

        // Worked on the funding side (a zone note): kept for a person to decide.
        $worked = $this->project(1);
        $zones->enroll($worked);
        \App\Models\ProjectZoneNote::create([
            'project_id' => $worked->id,
            'zone_id' => $worked->refresh()->zone_id,
            'notes' => 'Waiting on the lender.',
        ]);

        // Named in --except: kept.
        $excepted = $this->project(1);
        $zones->enroll($excepted);

        // Past Engineering now: not this command's business.
        $permitting = $this->project(4);
        $zones->enroll($permitting);

        $this->artisan('zones:remove-before-engineering', ['--dry-run' => true, '--except' => [$excepted->id]])
            ->expectsOutputToContain('Would remove 2 project(s)')
            ->assertSuccessful();
        $this->assertSame('NTP', $this->zoneOf($early), 'A dry run writes nothing.');

        $this->artisan('zones:remove-before-engineering', ['--except' => [$excepted->id]])
            ->expectsOutputToContain('Removed 2 project(s)')
            ->assertSuccessful();

        foreach ([$early, $archivedOnce] as $removed) {
            $this->assertNull($removed->fresh()->zone_id);
            $this->assertNull($removed->fresh()->zone_entered_at);
            $this->assertSame(0, ProjectZoneMovement::where('project_id', $removed->id)->count());
            $this->assertSame(0, \Spatie\Activitylog\Models\Activity::where('subject_type', Project::class)
                ->where('subject_id', $removed->id)->count());
        }

        foreach ([$cameBack, $worked, $excepted, $permitting] as $stays) {
            $this->assertNotNull($stays->fresh()->zone_id);
            $this->assertGreaterThan(0, ProjectZoneMovement::where('project_id', $stays->id)->count());
        }

        // Nothing left: a second run removes nothing.
        $this->artisan('zones:remove-before-engineering', ['--except' => [$excepted->id]])
            ->expectsOutputToContain('Removed 0 project(s)');

        // A removed project comes back on its own at Pre NTP once Engineering is done.
        $early->update(['department_id' => 4]);
        $this->taskIn($early, 4);
        $zones->handleDepartmentArrival($early->fresh(), 4, 3);
        $this->assertSame('Pre NTP', $this->zoneOf($early));
    }
}
