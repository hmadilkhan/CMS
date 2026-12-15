<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\DepartmentNote;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectZoneMovement;
use App\Models\ProjectZoneNote;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use App\Models\Zone;
use App\Services\ZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Zones module: the funding-side pipeline that runs beside the department
 * pipeline. See docs/zones.md.
 */
class ZoneWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function fundingManager(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);

        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Funding Manager']);

        foreach (['View Zones', 'Notes Section', 'Files Section', 'View Project'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission]));
        }

        $user->assignRole($role);

        return $user;
    }

    /** The factory also gives every user Employee: strip it to Funding Manager alone. */
    private function fundingManagerOnly(): User
    {
        $user = $this->fundingManager();
        $user->syncRoles([config('zones.role', 'Funding Manager')]);
        $this->assertTrue($user->fresh()->isZoneOnlyUser());

        return $user->fresh();
    }

    private function projectFixture(int $departmentId = 1): Project
    {
        Department::firstOrCreate(['id' => 1], ['name' => 'Deal Review']);
        Department::firstOrCreate(['id' => 2], ['name' => 'Site Survey']);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 1, 'name' => 'New Deals']);
        // ProjectController::show() looks this role up for the ticket panel.
        Role::firstOrCreate(['name' => 'Service Manager']);

        $salesPartner = SalesPartner::create(['name' => 'Zone Sales Partner']);
        $customer = Customer::create([
            'first_name' => 'Zone',
            'last_name' => 'Customer',
            'street' => '12 Zone Rd',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '555-444-4444',
            'email' => 'zone.customer@example.com',
            'sales_partner_id' => $salesPartner->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 12,
            'inverter_qty' => 1,
        ]);

        // The project page's department-fields component reads the customer's
        // finance option, so the fixture needs one to render.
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
            'department_id' => $departmentId,
            'sub_department_id' => 1,
            'project_name' => 'Zone Project',
            'code' => '9001',
            'budget' => 30000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        // ProjectController::show() reads the project's latest active task.
        Task::create([
            'project_id' => $project->id,
            'department_id' => $departmentId,
            'sub_department_id' => 1,
            'status' => 'In-Progress',
        ]);

        return $project;
    }

    public function test_the_five_zones_are_seeded_with_pre_ntp_and_archived_kept_off_the_columns(): void
    {
        $zones = app(ZoneService::class);

        $this->assertSame(
            ['Pre NTP', 'NTP', 'M1', 'M2', 'Archived'],
            Zone::orderBy('order')->pluck('name')->all()
        );

        $this->assertSame(['NTP', 'M1', 'M2'], $zones->boardZones()->pluck('name')->all());
        $this->assertSame(['Pre NTP', 'Archived'], $zones->boxedZones()->pluck('name')->all());
        $this->assertSame('Archived', $zones->archiveZone()->name);
        $this->assertCount(5, $zones->movableZones(), 'Both boxes stay valid move destinations.');
    }

    /*
     | Entry: arriving in Engineering enrolls a project with no zone at Pre NTP
     | (since 2026-12-09; before, it was Engineering -> Permitting, and until
     | 2026-12-03 Deal Review, with Site Survey promoting to NTP).
     */

    public function test_arriving_in_engineering_enrolls_the_project_at_pre_ntp(): void
    {
        $project = $this->projectFixture();

        app(ZoneService::class)->handleDepartmentArrival($project, 3);

        $this->assertSame('Pre NTP', $project->refresh()->zone->name);
        $this->assertDatabaseHas('project_zone_movements', [
            'project_id' => $project->id,
            'from_zone_id' => null,
            'is_auto' => true,
        ]);
    }

    public function test_coming_back_into_engineering_enrolls_a_project_with_no_zone(): void
    {
        $project = $this->projectFixture();

        // Permitting -> Engineering: it is in Engineering, so it belongs in Pre NTP.
        app(ZoneService::class)->handleDepartmentArrival($project, 3);

        $this->assertSame('Pre NTP', $project->refresh()->zone->name);
    }

    public function test_deal_review_site_survey_and_permitting_do_not_enroll_a_project(): void
    {
        $project = $this->projectFixture();
        $zones = app(ZoneService::class);

        $zones->handleDepartmentArrival($project, 1);
        $zones->handleDepartmentArrival($project->refresh(), 2);
        $zones->handleDepartmentArrival($project->refresh(), 4);
        $zones->handleDepartmentArrival($project->refresh(), 5);

        $this->assertNull($project->refresh()->zone_id);
    }

    public function test_site_survey_does_not_promote_a_pre_ntp_project_to_ntp(): void
    {
        $project = $this->projectFixture();
        $zones = app(ZoneService::class);

        $zones->enroll($project);
        $zones->handleDepartmentArrival($project->refresh(), 2);

        $this->assertSame('Pre NTP', $project->refresh()->zone->name);
    }

    public function test_a_department_move_never_pulls_a_manually_moved_zone_backwards(): void
    {
        $project = $this->projectFixture();
        $zones = app(ZoneService::class);
        $user = $this->fundingManager();
        $this->actingAs($user);

        $zones->handleDepartmentArrival($project, 3);
        $zones->move($project->refresh(), Zone::where('slug', 'm1')->value('id'), 'Funding approved.');

        // The project goes back to Engineering and forward again: its zone stays.
        $zones->handleDepartmentArrival($project->refresh(), 3);
        $zones->handleDepartmentArrival($project->refresh(), 4);

        $this->assertSame('M1', $project->refresh()->zone->name);
    }

    public function test_moving_a_project_into_engineering_through_the_move_endpoint_enrolls_it(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();

        $project = $this->projectFixture(2);
        Department::firstOrCreate(['id' => 3], ['name' => 'Engineering']);
        $engineeringLane = SubDepartment::create(['department_id' => 3, 'name' => 'Design Review']);

        $engineerUser = User::factory()->create(['user_type_id' => 2]);
        $engineerUser->assignRole(Role::firstOrCreate(['name' => 'Manager']));
        $engineer = \App\Models\Employee::create([
            'name' => 'Engineering Manager',
            'code' => 'EMP-ENG',
            'email' => 'engineering.manager@example.com',
            'phone' => '555-222-3333',
            'user_id' => $engineerUser->id,
        ]);
        $engineer->department()->attach(3);

        UserType::firstOrCreate(['name' => 'Admin']);
        $admin = User::factory()->create(['user_type_id' => 1]);
        $admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin']));

        $this->actingAs($admin)->post(route('move.project'), [
            'projectId' => $project->id,
            'departmentId' => 3,
            'subDepartmentId' => $engineeringLane->id,
            'taskId' => Task::where('project_id', $project->id)->value('id'),
            'notes' => 'Survey done.',
        ])->assertOk()->assertJson(['status' => 200]);

        $this->assertSame(3, (int) $project->refresh()->department_id);
        $this->assertSame('Pre NTP', $project->zone?->name);
    }

    /*
     | The first Permit Approval Date moves a Pre NTP project to NTP, which puts
     | it on the board as a card (since 2026-12-09).
     */

    public function test_the_permit_approval_date_moves_a_pre_ntp_project_to_ntp(): void
    {
        $project = $this->projectFixture();
        $zones = app(ZoneService::class);
        $zones->enroll($project);

        $this->assertTrue($zones->handlePermitApproval($project->refresh()));

        $this->assertSame('NTP', $project->refresh()->zone->name);
        $this->assertDatabaseHas('project_zone_movements', [
            'project_id' => $project->id,
            'from_zone_id' => Zone::where('slug', 'pre_ntp')->value('id'),
            'to_zone_id' => Zone::where('slug', 'ntp')->value('id'),
            'is_auto' => true,
            'user_id' => null,
        ]);
    }

    public function test_the_permit_approval_date_never_moves_a_project_out_of_another_zone(): void
    {
        $zones = app(ZoneService::class);
        $this->actingAs($this->fundingManager());

        $none = $this->projectFixture();
        $this->assertFalse($zones->handlePermitApproval($none));
        $this->assertNull($none->refresh()->zone_id);

        $m1 = $this->projectFixture();
        $zones->enroll($m1);
        $zones->move($m1->refresh(), Zone::where('slug', 'm1')->value('id'));
        $this->assertFalse($zones->handlePermitApproval($m1->refresh()));
        $this->assertSame('M1', $m1->refresh()->zone->name);
    }

    public function test_a_project_that_was_in_ntp_before_is_not_moved_again(): void
    {
        $project = $this->projectFixture();
        $zones = app(ZoneService::class);
        $this->actingAs($this->fundingManager());

        $zones->enroll($project);
        $zones->handlePermitApproval($project->refresh());

        // The Funding Manager puts it back in Pre NTP; the date is cleared and
        // entered again - it stays where they put it.
        $zones->move($project->refresh(), Zone::where('slug', 'pre_ntp')->value('id'));
        $this->assertFalse($zones->handlePermitApproval($project->refresh()));

        $this->assertSame('Pre NTP', $project->refresh()->zone->name);
    }

    public function test_saving_the_permit_approval_date_moves_the_project_only_the_first_time(): void
    {
        $project = $this->projectFixture(4);
        Department::firstOrCreate(['id' => 4], ['name' => 'Permitting']);
        $zones = app(ZoneService::class);
        $zones->enroll($project);
        $ntp = Zone::where('slug', 'ntp')->value('id');
        $preNtp = Zone::where('slug', 'pre_ntp')->value('id');

        $admin = User::factory()->create(['user_type_id' => 1]);
        $admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin']));
        $this->actingAs($admin);

        $save = fn (?string $date) => Livewire::test(\App\Livewire\Project\ProjectFields\EditFields::class, ['project' => $project->fresh()])
            ->set('permitting_approval_date', $date)
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success');

        // Saving the form without the date moves nothing.
        $save(null);
        $this->assertSame($preNtp, (int) $project->refresh()->zone_id);

        // First entry: Pre NTP -> NTP.
        $save('2026-12-09');
        $this->assertSame($ntp, (int) $project->refresh()->zone_id);

        // Back to Pre NTP by hand, then the date cleared and entered again.
        $zones->move($project->refresh(), $preNtp);
        $save(null);
        $save('2026-12-10');
        $this->assertSame($preNtp, (int) $project->refresh()->zone_id);
    }

    public function test_an_enrolled_project_page_shows_a_tab_for_every_zone(): void
    {
        $project = $this->projectFixture();
        app(ZoneService::class)->enroll($project);

        $response = $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id));

        $response->assertOk()->assertSee('id="zoneDetailTabs"', false);

        // Every zone gets a tab, not only the one the project has reached.
        foreach (Zone::orderBy('order')->get() as $zone) {
            $response->assertSee('id="zone-detail-tab-'.$zone->id.'"', false);
        }
    }

    public function test_the_zone_bar_shows_the_department_and_sub_department_the_project_is_in(): void
    {
        $project = $this->projectFixture();
        app(ZoneService::class)->enroll($project);

        $html = $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->getContent();

        $start = strpos($html, 'class="zone-status-department"');
        $this->assertNotFalse($start, 'The zone bar carries no department.');
        $pill = substr($html, $start, 1200);

        $this->assertStringContainsString(
            '<span class="zone-status-department-name">'.$project->department->name.'</span>',
            $pill
        );
        $this->assertStringContainsString(
            '<span class="zone-status-department-sub">'.$project->subdepartment->name.'</span>',
            $pill
        );
    }

    public function test_the_page_opens_on_the_tab_of_the_zone_the_project_is_in(): void
    {
        $project = $this->projectFixture();
        $zones = app(ZoneService::class);
        $this->actingAs($this->fundingManager());

        $zones->enroll($project);
        $zones->move($project->refresh(), Zone::where('slug', 'm1')->value('id'));

        $html = $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->getContent();

        foreach (Zone::orderBy('order')->get() as $zone) {
            // The button markup runs class -> id, so read back from the id.
            $position = strpos($html, 'id="zone-detail-tab-'.$zone->id.'"');
            $button = substr($html, max(0, $position - 150), 200);

            $this->assertSame(
                $zone->slug === 'm1',
                str_contains($button, 'nav-link active'),
                "Zone {$zone->name} has the wrong active state."
            );
        }
    }

    public function test_a_project_with_no_zone_shows_no_zones_section(): void
    {
        // Created straight into Site Survey and never enrolled.
        $project = $this->projectFixture(2);

        $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertDontSee('id="zoneDetailTabs"', false);
    }

    public function test_the_board_is_gated_by_the_view_zones_permission(): void
    {
        $outsider = User::factory()->create(['user_type_id' => 1]);
        $outsider->assignRole(Role::firstOrCreate(['name' => 'Employee']));

        $this->actingAs($outsider)->get(route('zones.board'))->assertForbidden();
        $this->actingAs($this->fundingManager())->get(route('zones.board'))->assertOk();
    }

    public function test_the_old_zones_url_hands_the_user_to_the_projects_page_tab(): void
    {
        $this->actingAs($this->fundingManager())
            ->get(route('zones.index'))
            ->assertRedirect(route('projects.index', ['tab' => 'zones']));
    }

    public function test_the_projects_page_carries_the_operational_and_zones_tabs(): void
    {
        $this->projectFixture();

        $this->actingAs($this->fundingManager())
            ->get(route('projects.index'))
            ->assertOk()
            ->assertSee('id="workspace-tab-operational"', false)
            ->assertSee('id="workspace-tab-zones"', false)
            ->assertSee('id="zoneBoardContainer"', false);
    }

    public function test_the_board_lists_enrolled_projects_as_kanban_columns(): void
    {
        $zones = app(ZoneService::class);
        $this->actingAs($this->fundingManager());

        $waiting = $this->projectFixture();
        $waiting->update(['code' => '9201']);
        $zones->enroll($waiting);

        $permitted = $this->projectFixture();
        $permitted->update(['code' => '9202']);
        $zones->enroll($permitted);
        $zones->handlePermitApproval($permitted->refresh());

        $archived = $this->projectFixture();
        $archived->update(['code' => '9203']);
        $zones->enroll($archived);
        $zones->move($archived->refresh(), $zones->archiveZone()->id);

        $board = $this->get(route('zones.board'))->assertOk()->getContent();

        // One column per open zone; Pre NTP and Archived are boxes. Matched on
        // the column header itself: "Archived" is also a department, so it
        // legitimately appears in the board's department filter strip.
        $columnHeader = fn (string $zone) => 'icofont-layers me-2"></i>'.$zone;

        $this->assertSame(3, substr_count($board, 'class="zone-column"'));
        $this->assertStringContainsString($columnHeader('NTP'), $board);
        $this->assertStringNotContainsString($columnHeader('Pre NTP'), $board);
        $this->assertStringNotContainsString($columnHeader('Archived'), $board);

        // The permitted project is a card on the board; the other two are not.
        $this->assertStringContainsString('9202', $board);
        $this->assertStringNotContainsString('9201', $board);
        $this->assertStringNotContainsString('9203', $board);

        // Each box has its own button.
        $this->assertStringContainsString('data-zone-board-box="pre_ntp"', $board);
        $this->assertStringContainsString('data-zone-board-box="archived"', $board);

        // The card is the projects page card.
        $this->assertStringContainsString('class="card project-card border-0"', $board);
        $this->assertStringContainsString('progress-modern', $board);

        // The Pre NTP box: its one column and nothing else.
        $preNtpBox = $this->get(route('zones.board', ['box' => 'pre_ntp']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($preNtpBox, 'class="zone-column"'));
        $this->assertStringContainsString($columnHeader('Pre NTP'), $preNtpBox);
        $this->assertStringContainsString('9201', $preNtpBox);
        $this->assertStringNotContainsString('9202', $preNtpBox);
        $this->assertStringContainsString('data-zone-board-box=""', $preNtpBox, 'A box offers the way back.');

        // The archive, by its new name and the older archived=1.
        foreach ([['box' => 'archived'], ['archived' => 1]] as $query) {
            $archiveBox = $this->get(route('zones.board', $query))->assertOk()->getContent();
            $this->assertSame(1, substr_count($archiveBox, 'class="zone-column"'));
            $this->assertStringContainsString($columnHeader('Archived'), $archiveBox);
            $this->assertStringContainsString('9203', $archiveBox);
        }

        // A slug that is not a box falls back to the columns.
        $this->assertSame(3, substr_count($this->get(route('zones.board', ['box' => 'm1']))->getContent(), 'class="zone-column"'));
    }

    public function test_each_lane_is_ordered_by_sold_date_oldest_first(): void
    {
        $zones = app(ZoneService::class);

        // Same lane, three different deals. Created newest-sold first, so the
        // insertion order is the opposite of the order the lane must draw.
        $newest = $this->projectFixture();
        $newest->update(['code' => '9103']);
        $newest->customer->update(['sold_date' => '2026-06-01']);

        $oldest = $this->projectFixture();
        $oldest->update(['code' => '9101']);
        $oldest->customer->update(['sold_date' => '2023-02-14']);

        $middle = $this->projectFixture();
        $middle->update(['code' => '9102']);
        $middle->customer->update(['sold_date' => '2025-01-09']);

        foreach ([$newest, $oldest, $middle] as $project) {
            $zones->enroll($project);
        }

        $board = $this->actingAs($this->fundingManager())
            ->get(route('zones.board', ['box' => 'pre_ntp']))
            ->assertOk()
            ->getContent();

        $positionOf = function (string $code) use ($board) {
            $position = strpos($board, $code);
            $this->assertNotFalse($position, "Project {$code} is missing from the board.");

            return $position;
        };

        $this->assertTrue($positionOf('9101') < $positionOf('9102'));
        $this->assertTrue($positionOf('9102') < $positionOf('9103'));
    }

    public function test_the_move_endpoint_records_the_move_and_rejects_a_no_op(): void
    {
        $project = $this->projectFixture();
        app(ZoneService::class)->enroll($project);
        $user = $this->fundingManager();
        $m2 = Zone::where('slug', 'm2')->first();

        $this->actingAs($user)->postJson(route('zones.move'), [
            'project_id' => $project->id,
            'zone_id' => $m2->id,
            'note' => 'Milestone 2 funded.',
        ])->assertOk()->assertJson(['status' => 200]);

        $this->assertSame('M2', $project->refresh()->zone->name);
        $this->assertDatabaseHas('project_zone_movements', [
            'project_id' => $project->id,
            'to_zone_id' => $m2->id,
            'user_id' => $user->id,
            'note' => 'Milestone 2 funded.',
            'is_auto' => false,
        ]);

        // Moving it where it already is changes nothing.
        $this->actingAs($user)->postJson(route('zones.move'), [
            'project_id' => $project->id,
            'zone_id' => $m2->id,
        ])->assertStatus(422);

        $this->assertSame(1, ProjectZoneMovement::where('to_zone_id', $m2->id)->count());
    }

    public function test_zone_notes_are_stored_apart_from_department_notes(): void
    {
        $project = $this->projectFixture();
        app(ZoneService::class)->enroll($project);
        $project->refresh();

        $this->actingAs($this->fundingManager());

        Livewire::test(\App\Livewire\Project\NotesSection::class, [
            'projectId' => $project->id,
            'departmentId' => $project->department_id,
            'projectDepartmentId' => $project->department_id,
            'zoneId' => $project->zone_id,
            'projectZoneId' => $project->zone_id,
        ])
            ->set('departmentNote', 'Funding paperwork received.')
            ->call('save');

        $this->assertDatabaseHas('project_zone_notes', [
            'project_id' => $project->id,
            'zone_id' => $project->zone_id,
            'notes' => 'Funding paperwork received.',
        ]);
        $this->assertSame(0, DepartmentNote::where('project_id', $project->id)->count());
        $this->assertSame(1, ProjectZoneNote::where('project_id', $project->id)->count());
    }

    public function test_only_the_current_zone_tab_is_editable(): void
    {
        $project = $this->projectFixture();
        app(ZoneService::class)->enroll($project);
        $project->refresh();

        $this->actingAs($this->fundingManager());

        $otherZoneId = Zone::where('slug', 'm2')->value('id');

        $params = fn ($zoneId) => [
            'projectId' => $project->id,
            'departmentId' => $project->department_id,
            'projectDepartmentId' => $project->department_id,
            'zoneId' => $zoneId,
            'projectZoneId' => $project->zone_id,
        ];

        // The zone the project is in right now: the editor is there.
        Livewire::test(\App\Livewire\Project\NotesSection::class, $params($project->zone_id))
            ->assertSee('Add New Notes');
        Livewire::test(\App\Livewire\Project\EnhancedFilesSection::class, $params($project->zone_id))
            ->assertSee('Upload Files');

        // Any other zone: read-only.
        Livewire::test(\App\Livewire\Project\NotesSection::class, $params($otherZoneId))
            ->assertDontSee('Add New Notes');
        Livewire::test(\App\Livewire\Project\EnhancedFilesSection::class, $params($otherZoneId))
            ->assertDontSee('Upload Files');
    }

    public function test_a_department_note_still_goes_to_department_notes(): void
    {
        $project = $this->projectFixture();
        $this->actingAs($this->fundingManager());

        Livewire::test(\App\Livewire\Project\NotesSection::class, [
            'projectId' => $project->id,
            'departmentId' => $project->department_id,
            'projectDepartmentId' => $project->department_id,
        ])
            ->set('departmentNote', 'Deal review note.')
            ->call('save');

        $this->assertSame(1, DepartmentNote::where('project_id', $project->id)->count());
        $this->assertSame(0, ProjectZoneNote::where('project_id', $project->id)->count());
        $this->assertSame(0, ProjectFile::where('project_id', $project->id)->count());
    }

    /* ---------------------------------------------------------------------
     | Zone fields. Since 2026-12-04 a zone's approval is filed in the zone
     | after it: NTP collects the NTP Submittal Date; M1 the NTP Approval Date +
     | M1 Submittal Date; M2 the M1 Approval Date + M2 Submittal Date + M2
     | Approval Date. Since 2026-12-15 moving FORWARD out of a zone needs that
     | zone's fields filled; moving back or to the archive needs nothing.
     --------------------------------------------------------------------- */

    /** A project the Funding Manager has moved on to the NTP zone. */
    private function projectInNtpZone(): Project
    {
        $project = $this->projectFixture();
        $zones = app(ZoneService::class);

        $zones->enroll($project);
        $zones->move($project->refresh(), (int) Zone::where('slug', 'ntp')->value('id'));

        return $project->refresh();
    }

    /** The whole <input ...> tag carrying this id attribute, however its attributes wrap. */
    private function inputTag(string $html, string $idAttribute): string
    {
        $start = strpos($html, $idAttribute);
        $this->assertNotFalse($start, 'The input is not on the page.');

        return substr($html, $start, strpos($html, '>', $start) - $start);
    }

    /** A project sitting in M1, whose tab collects the NTP Approval Date. */
    private function projectInM1Zone(): Project
    {
        $project = $this->projectInNtpZone();
        app(ZoneService::class)->move($project, Zone::where('slug', 'm1')->value('id'));

        return $project->refresh();
    }

    public function test_each_tab_carries_the_fields_the_client_asked_for_in_order(): void
    {
        $zones = app(ZoneService::class);
        $labels = fn (string $slug) => array_column($zones->tabFields(Zone::where('slug', $slug)->firstOrFail()), 'label');

        $this->assertSame([], $labels('pre_ntp'));
        $this->assertSame(['NTP Submittal Date'], $labels('ntp'));
        $this->assertSame(['NTP Approval Date', 'M1 Submittal Date'], $labels('m1'));
        $this->assertSame(['M1 Approval Date', 'M2 Submittal Date', 'M2 Approval Date'], $labels('m2'));
        $this->assertSame([], $labels('archived'));
    }

    public function test_the_m1_tab_carries_the_ntp_approval_date_and_only_the_current_zone_may_edit_it(): void
    {
        $project = $this->projectInM1Zone();
        $ntpZoneId = Zone::where('slug', 'ntp')->value('id');
        $m1ZoneId = Zone::where('slug', 'm1')->value('id');
        $input = 'id="zone-field-'.$m1ZoneId.'-ntp_approval_date"';

        $html = $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertSee($input, false)
            ->assertDontSee('id="zone-field-'.$ntpZoneId.'-ntp_approval_date"', false)
            ->getContent();

        $this->assertStringNotContainsString(
            'disabled',
            $this->inputTag($html, $input),
            'The project is in M1, so its own tab must be editable.'
        );

        // Moved on to M2: the M1 tab keeps showing the date, read-only.
        app(ZoneService::class)->move($project, Zone::where('slug', 'm2')->value('id'));

        $html = $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertSee($input, false)
            ->getContent();

        $this->assertStringContainsString(
            'disabled',
            $this->inputTag($html, $input),
            'A zone the project has left must be read-only.'
        );
    }

    public function test_the_zone_fields_endpoint_writes_only_the_zone_the_project_is_in(): void
    {
        $project = $this->projectInM1Zone();
        $user = $this->fundingManager();

        $this->actingAs($user)
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $project->zone_id,
                'ntp_approval_date' => '2026-08-11',
            ])
            ->assertOk();

        $this->assertSame('2026-08-11', substr((string) $project->refresh()->ntp_approval_date, 0, 10));

        // The same field, asked for through a zone the project is not in.
        $this->actingAs($user)
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => Zone::where('slug', 'm2')->value('id'),
                'ntp_approval_date' => '2026-09-09',
            ])
            ->assertStatus(422);

        // ...and through the NTP tab, which no longer collects it.
        $project->forceFill(['zone_id' => Zone::where('slug', 'ntp')->value('id')])->save();
        $this->actingAs($user)
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $project->zone_id,
                'ntp_approval_date' => '2026-09-09',
            ])
            ->assertStatus(422);

        $this->assertSame('2026-08-11', substr((string) $project->refresh()->ntp_approval_date, 0, 10));
    }

    public function test_a_submittal_date_is_kept_per_zone_and_fires_nothing(): void
    {
        $project = $this->projectInNtpZone();
        $ntp = Zone::where('slug', 'ntp')->firstOrFail();
        $user = $this->fundingManager();

        $this->actingAs($user)
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $ntp->id,
                'zone_ntp_submittal_date' => '2026-12-01',
            ])
            ->assertOk();

        $zones = app(ZoneService::class);
        $this->assertSame('2026-12-01', $zones->submittalDate($project, $ntp));
        $this->assertNull($zones->approvalDate($project, $ntp));
        $this->assertSame(0, \App\Models\AccountTransaction::where('project_id', $project->id)->count());

        // Shown in the NTP tab with its value.
        $this->actingAs($user)
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertSee('NTP Submittal Date')
            ->assertSee('id="zone-field-'.$ntp->id.'-zone_ntp_submittal_date"', false)
            ->assertSee('value="2026-12-01"', false);

        // Clearing it stores NULL.
        $this->actingAs($user)
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $ntp->id,
                'zone_ntp_submittal_date' => '',
            ])
            ->assertOk();

        $this->assertNull($zones->submittalDate($project, $ntp));
    }

    public function test_the_m2_tab_files_m1_and_m2_approval_dates_under_their_own_zones(): void
    {
        $project = $this->projectInM1Zone();
        $m1 = Zone::where('slug', 'm1')->firstOrFail();
        $m2 = Zone::where('slug', 'm2')->firstOrFail();
        $zones = app(ZoneService::class);
        $zones->move($project, $m2->id);

        $this->actingAs($this->fundingManager())
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $m2->id,
                'zone_m1_approval_date' => '2026-12-02',
                'zone_m2_submittal_date' => '2026-12-03',
                'zone_m2_approval_date' => '2026-12-04',
            ])
            ->assertOk();

        $this->assertSame('2026-12-02', $zones->approvalDate($project, $m1));
        $this->assertSame('2026-12-03', $zones->submittalDate($project, $m2));
        $this->assertSame('2026-12-04', $zones->approvalDate($project, $m2));
    }

    /**
     * Reported from production: the Funding Manager moved a project's zone back
     * and the tab offered the date and a Save button - and the date did not
     * save. Since 2026-12-04 the date lives in M1, so: M1 -> M2 -> back to M1.
     */
    public function test_a_project_moved_back_to_m1_can_have_its_date_saved(): void
    {
        $project = $this->projectInM1Zone();
        $zones = app(ZoneService::class);

        $zones->move($project, Zone::where('slug', 'm2')->value('id'), 'Funded.');
        $zones->move($project->refresh(), Zone::where('slug', 'm1')->value('id'), 'Back for the date.');

        $project = $project->refresh();
        $m1ZoneId = Zone::where('slug', 'm1')->value('id');
        $this->assertSame($m1ZoneId, (int) $project->zone_id);

        $input = 'id="zone-field-'.$m1ZoneId.'-ntp_approval_date"';
        $html = $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString(
            'disabled',
            $this->inputTag($html, $input),
            'The project is back in M1, so the date must be editable again.'
        );

        $this->actingAs($this->fundingManager())
            ->postJson(route('zones.fields'), [
                'project_id' => (string) $project->id,   // the form sends data attributes, i.e. strings
                'zone_id' => (string) $project->zone_id,
                'ntp_approval_date' => '2026-08-20',
            ])
            ->assertOk();

        $this->assertSame('2026-08-20', substr((string) $project->refresh()->ntp_approval_date, 0, 10));
    }

    /**
     * The tab saves with fetch, but the form is a real form: if that script never
     * runs, the browser's own submit has to save too. A button that silently does
     * nothing is what this whole area was reported for.
     */
    public function test_the_fields_form_saves_without_javascript(): void
    {
        $project = $this->projectInM1Zone();

        $this->actingAs($this->fundingManager())
            ->post(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $project->zone_id,
                'ntp_approval_date' => '2026-08-20',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('2026-08-20', substr((string) $project->refresh()->ntp_approval_date, 0, 10));
    }

    public function test_a_refused_plain_form_post_says_why_instead_of_returning_json(): void
    {
        $project = $this->projectInM1Zone();

        $this->actingAs($this->fundingManager())
            ->post(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => Zone::where('slug', 'm2')->value('id'),
                'ntp_approval_date' => '2026-09-09',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertNull($project->refresh()->ntp_approval_date);
    }

    /**
     * The reported bug, at its root: the department-fields component opened
     * <form id="mainForm"> and closed it with another "<form>" instead of
     * "</form>". An unclosed form swallows the markup that follows it, so the
     * zone Save button became a submit button of THAT form - clicking it ran
     * the department fields' Livewire update and the NTP date went nowhere.
     *
     * A page whose form tags do not balance can break any form rendered after
     * the offender, so this guards the whole page rather than that one blade.
     */
    public function test_the_project_page_closes_every_form_it_opens(): void
    {
        $project = $this->projectInNtpZone();

        $html = $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->getContent();

        $this->assertSame(
            preg_match_all('/<form\b/i', $html),
            preg_match_all('/<\/form>/i', $html),
            'An unclosed <form> swallows every form rendered after it.'
        );
    }

    public function test_the_form_carries_an_action_a_browser_can_post_on_its_own(): void
    {
        $project = $this->projectInNtpZone();

        $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertSee('action="'.route('zones.fields').'"', false)
            ->assertSee('name="project_id"', false);
    }

    public function test_a_zone_with_no_fields_of_its_own_saves_nothing(): void
    {
        $project = $this->projectFixture();
        app(ZoneService::class)->enroll($project);

        // Pre NTP declares no fields, so its tab has nothing to write.
        $this->actingAs($this->fundingManager())
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $project->refresh()->zone_id,
                'ntp_approval_date' => '2026-08-11',
            ])
            ->assertStatus(422);

        $this->assertNull($project->refresh()->ntp_approval_date);
    }

    public function test_a_funding_manager_only_user_sees_the_department_fields_read_only(): void
    {
        $project = $this->projectFixture();
        app(ZoneService::class)->enroll($project);
        $project->update(['utility_company' => 'Zone Test Utility']);
        $user = $this->fundingManagerOnly();

        $this->actingAs($user)
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertSee('Department Fields')
            ->assertSee('Zone Test Utility');

        // Even on the department the project is in, the form is the read-only one.
        Livewire::actingAs($user)
            ->test(\App\Livewire\Project\ProjectFields::class, [
                'project' => $project,
                'taskId' => null,
                'departmentId' => 1,
                'projectDepartmentId' => 1,
                'ghost' => null,
                'viewSource' => 'crm',
            ])
            ->assertSeeLivewire(\App\Livewire\Project\ProjectFields\ViewFields::class)
            ->assertDontSeeLivewire(\App\Livewire\Project\ProjectFields\EditFields::class);
    }

    public function test_a_funding_manager_only_user_sees_the_zones_section_before_the_department_notes(): void
    {
        $project = $this->projectFixture();
        app(ZoneService::class)->enroll($project);

        $html = $this->actingAs($this->fundingManagerOnly())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->getContent();

        $zones = strpos($html, 'id="zoneDetailTabs"');
        $departments = strpos($html, 'id="departmentDetailTabs"');

        $this->assertNotFalse($zones);
        $this->assertNotFalse($departments);
        $this->assertLessThan($departments, $zones, 'Zones should come before the department notes.');
        $this->assertSame(1, substr_count($html, 'id="zoneDetailTabs"'), 'The Zones section is drawn once.');
        $this->assertStringContainsString('</i>Project Notes</span>', $html);
    }

    public function test_a_funding_manager_with_another_role_keeps_the_department_notes_first(): void
    {
        $project = $this->projectFixture();
        app(ZoneService::class)->enroll($project);

        // The fixture's user also holds Employee, so is not Zones-only.
        $html = $this->actingAs($this->fundingManager())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->getContent();

        $this->assertLessThan(
            strpos($html, 'id="zoneDetailTabs"'),
            strpos($html, 'id="departmentDetailTabs"'),
            'The department section should stay first.'
        );
        $this->assertStringNotContainsString('</i>Project Notes</span>', $html);
    }

    public function test_a_funding_manager_only_user_cannot_save_department_fields(): void
    {
        $project = $this->projectFixture();
        $project->update(['utility_company' => 'Before']);
        $user = $this->fundingManagerOnly();

        Livewire::actingAs($user)
            ->test(\App\Livewire\Project\ProjectFields\EditFields::class, [
                'project' => $project,
                'departmentId' => 1,
                'ghost' => null,
            ])
            ->set('utility_company', 'After')
            ->call('updateProjectFields')
            ->assertForbidden();

        $this->assertSame('Before', $project->refresh()->utility_company);
    }

    public function test_a_funding_manager_with_another_role_still_edits_the_current_department(): void
    {
        $project = $this->projectFixture();
        $user = $this->fundingManager();
        $user->assignRole(Role::firstOrCreate(['name' => 'Manager']));

        Livewire::actingAs($user)
            ->test(\App\Livewire\Project\ProjectFields::class, [
                'project' => $project,
                'taskId' => null,
                'departmentId' => 1,
                'projectDepartmentId' => 1,
                'ghost' => null,
                'viewSource' => 'crm',
            ])
            ->assertSeeLivewire(\App\Livewire\Project\ProjectFields\EditFields::class);
    }

    public function test_deal_review_department_fields_no_longer_carry_the_ntp_approval_date(): void
    {
        $project = $this->projectFixture();
        $this->actingAs($this->fundingManager());

        Livewire::test(\App\Livewire\Project\ProjectFields\EditFields::class, [
            'project' => $project,
            'departmentId' => 1,
            'ghost' => null,
        ])
            ->assertSee('Utility Company')
            ->assertDontSee('NTP Approval Date');

        Livewire::test(\App\Livewire\Project\ProjectFields\ViewFields::class, [
            'project' => $project,
            'departmentId' => 1,
        ])
            ->assertSee('Utility Company')
            ->assertDontSee('NTP Approval Date');
    }
    /**
     * Reported from production: a Funding-Manager-only user had no Dashboard
     * link, though they hold the Dashboard permission. The Zones-only sidebar
     * now carries it, still behind that permission.
     */
    public function test_a_funding_manager_only_user_gets_the_dashboard_link_when_permitted(): void
    {
        $this->projectFixture();
        $user = $this->fundingManager();

        $this->actingAs($user)->get(route('projects.index'))
            ->assertOk()
            ->assertDontSee('<span>Dashboard</span>', false);

        $user->givePermissionTo(Permission::firstOrCreate(['name' => 'Dashboard']));

        $this->actingAs($user->fresh())->get(route('projects.index'))
            ->assertOk()
            ->assertSee('<span>Dashboard</span>', false);
    }

    /** Reported from production: the Funding Manager could not be @mentioned. */
    public function test_a_funding_manager_can_be_mentioned_in_notes(): void
    {
        $project = $this->projectFixture();
        $manager = $this->fundingManager();
        \App\Models\Employee::create([
            'name' => 'Funding Person',
            'code' => 'EMP-FUND',
            'email' => 'funding.person@example.com',
            'phone' => '555-444-4445',
            'user_id' => $manager->id,
        ]);

        $this->actingAs($manager);

        $employees = Livewire::test(\App\Livewire\Project\NotesSection::class, [
            'projectId' => $project->id,
            'departmentId' => $project->department_id,
            'projectDepartmentId' => $project->department_id,
        ])->get('employees');

        $this->assertContains($manager->id, array_column($employees, 'id'));
    }
    public function test_moving_forward_needs_the_fields_of_the_zone_being_left(): void
    {
        $project = $this->projectInNtpZone();
        $m1 = Zone::where('slug', 'm1')->first();

        $this->actingAs($this->fundingManager())->postJson(route('zones.move'), [
            'project_id' => $project->id,
            'zone_id' => $m1->id,
        ])->assertStatus(422)
            ->assertJson(['requires' => 'zone_fields'])
            ->assertJsonPath('missing_fields.0.input', 'zone_ntp_submittal_date')
            ->assertJsonPath('missing_fields.0.label', 'NTP Submittal Date');

        $this->assertSame('ntp', $project->refresh()->zone->slug);
    }

    public function test_the_board_popup_files_the_missing_fields_with_the_move(): void
    {
        $project = $this->projectInNtpZone();
        $ntp = Zone::where('slug', 'ntp')->first();
        $m1 = Zone::where('slug', 'm1')->first();

        $this->actingAs($this->fundingManager())->postJson(route('zones.move'), [
            'project_id' => $project->id,
            'zone_id' => $m1->id,
            'fields' => ['zone_ntp_submittal_date' => '2026-12-10'],
        ])->assertOk();

        $project->refresh();
        $this->assertSame('m1', $project->zone->slug);
        $this->assertSame('2026-12-10', app(ZoneService::class)->submittalDate($project, $ntp));
    }

    public function test_only_the_fields_still_empty_are_asked_for(): void
    {
        $project = $this->projectInM1Zone();
        $project->forceFill(['ntp_approval_date' => '2026-12-01'])->save();
        $m2 = Zone::where('slug', 'm2')->first();
        $user = $this->fundingManager();

        $this->actingAs($user)->getJson(route('zones.move-fields', ['project_id' => $project->id, 'zone_id' => $m2->id]))
            ->assertOk()
            ->assertExactJson(['fields' => [
                ['input' => 'zone_m1_submittal_date', 'label' => 'M1 Submittal Date', 'type' => 'date'],
            ]]);

        // A date that is not a date is refused, and nothing moves.
        $this->actingAs($user)->postJson(route('zones.move'), [
            'project_id' => $project->id,
            'zone_id' => $m2->id,
            'fields' => ['zone_m1_submittal_date' => 'not a date'],
        ])->assertStatus(422);

        $this->assertSame('m1', $project->refresh()->zone->slug);
    }

    public function test_moving_back_or_to_the_archive_needs_no_fields(): void
    {
        $user = $this->fundingManager();
        $ntp = Zone::where('slug', 'ntp')->first();
        $archived = Zone::where('slug', 'archived')->first();

        $back = $this->projectInM1Zone();
        $this->actingAs($user)->getJson(route('zones.move-fields', ['project_id' => $back->id, 'zone_id' => $ntp->id]))
            ->assertOk()->assertExactJson(['fields' => []]);
        $this->actingAs($user)->postJson(route('zones.move'), [
            'project_id' => $back->id,
            'zone_id' => $ntp->id,
        ])->assertOk();
        $this->assertSame('ntp', $back->refresh()->zone->slug);

        $this->actingAs($user)->postJson(route('zones.move'), [
            'project_id' => $back->id,
            'zone_id' => $archived->id,
        ])->assertOk();
        $this->assertSame('archived', $back->refresh()->zone->slug);
    }

    public function test_the_automatic_moves_are_not_held_by_zone_fields(): void
    {
        // Pre NTP has no fields, and the service-level move (automatic rules,
        // backfills) never asks: only the board's endpoint does.
        $project = $this->projectInNtpZone();
        app(ZoneService::class)->move($project, (int) Zone::where('slug', 'm2')->value('id'));

        $this->assertSame('m2', $project->refresh()->zone->slug);
    }
}
