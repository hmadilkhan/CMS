<?php

namespace Tests\Feature;

use App\Livewire\Project\EnhancedFilesSection;
use App\Livewire\Project\NotesSection;
use App\Models\Customer;
use App\Models\Department;
use App\Models\DepartmentNote;
use App\Models\Employee;
use App\Models\NotesMention;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use App\Notifications\NoteMentionedNotification;
use App\Services\MentionLaneEditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A mention's link lends the mentioned employee their own department's Notes
 * and Files on the project for 7 days, without the project moving there.
 */
class MentionLaneEditTest extends TestCase
{
    use RefreshDatabase;

    private const DEAL_REVIEW = 1;
    private const ENGINEERING = 3;
    private const INSTALLATION = 5;

    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        UserType::firstOrCreate(['name' => 'Admin']);
        Permission::firstOrCreate(['name' => 'Notes Section']);
        Permission::firstOrCreate(['name' => 'Files Section']);
        Role::firstOrCreate(['name' => 'Super Admin']);
        Role::firstOrCreate(['name' => 'Manager']);

        foreach ([self::DEAL_REVIEW => 'Deal Review', self::ENGINEERING => 'Engineering', self::INSTALLATION => 'Installation'] as $id => $name) {
            Department::create(['id' => $id, 'name' => $name, 'sort_order' => $id]);
            SubDepartment::create(['id' => $id, 'department_id' => $id, 'name' => $name . ' Lane']);
        }

        $admin = User::factory()->create(['user_type_id' => 1]);
        $admin->assignRole('Super Admin');
        $admin->givePermissionTo(['Notes Section', 'Files Section']);

        $jereme = $this->managerIn(self::ENGINEERING, 'Jereme Silva', 'EMP-ENG');
        $installer = $this->managerIn(self::INSTALLATION, 'Ivy Installer', 'EMP-INS');

        $customer = Customer::create([
            'first_name' => 'Mention',
            'last_name' => 'Customer',
            'street' => '1 Lane St',
            'city' => 'Phoenix',
            'state' => 'AZ',
            'zipcode' => '85001',
            'phone' => '(555) 555-5555',
            'email' => 'mention.customer@example.com',
            'sales_partner_id' => SalesPartner::create(['name' => 'Mention Partner'])->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 10,
            'inverter_type_id' => 1,
            'module_type_id' => 1,
            'inverter_qty' => 1,
            'module_value' => 4000,
        ]);

        $project = Project::create([
            'customer_id' => $customer->id,
            'department_id' => self::INSTALLATION,
            'sub_department_id' => self::INSTALLATION,
            'project_name' => 'Mention Project',
            'budget' => 25000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        $engineeringTask = Task::create([
            'project_id' => $project->id,
            'employee_id' => $installer['employee']->id,
            'department_id' => self::ENGINEERING,
            'sub_department_id' => self::ENGINEERING,
            'status' => 'Completed',
        ]);
        $installationTask = Task::create([
            'project_id' => $project->id,
            'employee_id' => $installer['employee']->id,
            'department_id' => self::INSTALLATION,
            'sub_department_id' => self::INSTALLATION,
            'status' => 'In-Progress',
        ]);

        $this->fixture = compact('admin', 'jereme', 'installer', 'project', 'engineeringTask', 'installationTask');
    }

    private function managerIn(int $departmentId, string $name, string $code): array
    {
        $user = User::factory()->create(['user_type_id' => 2, 'name' => $name]);
        $user->assignRole('Manager');
        $user->givePermissionTo(['Notes Section', 'Files Section']);

        $employee = Employee::create([
            'name' => $name,
            'code' => $code,
            'email' => strtolower($code) . '@example.com',
            'phone' => '555-000-0000',
            'user_id' => $user->id,
        ]);
        $employee->department()->attach($departmentId);

        return ['user' => $user, 'employee' => $employee];
    }

    /** The admin writes a note in the Installation tab mentioning Jereme; returns the emailed link. */
    private function mentionJereme(): string
    {
        Notification::fake();
        $jereme = $this->fixture['jereme']['user'];

        Livewire::actingAs($this->fixture['admin'])
            ->test(NotesSection::class, $this->notesProps(self::INSTALLATION))
            ->set('departmentNote', 'Please check the plan set @' . $jereme->id . ':Jereme')
            ->call('save')
            ->assertHasNoErrors();

        $link = null;
        Notification::assertSentTo($jereme, NoteMentionedNotification::class, function ($notification) use (&$link) {
            $link = $notification->projectUrl();

            return true;
        });

        return $link;
    }

    private function notesProps(int $departmentId): array
    {
        return [
            'projectId' => $this->fixture['project']->id,
            'taskId' => $this->fixture['installationTask']->id,
            'departmentId' => $departmentId,
            'projectDepartmentId' => self::INSTALLATION,
            'ghost' => '',
            'viewSource' => 'crm',
        ];
    }

    private function firstMentionId(): int
    {
        return (int) NotesMention::orderBy('id')->value('id');
    }

    /** The notice the project page shows for ?mention=<Jereme's first mention>. */
    private function assertNotice(string $type, string $contains): void
    {
        $this->app->forgetScopedInstances();
        $notice = app(MentionLaneEditService::class)
            ->noticeFor($this->firstMentionId(), $this->fixture['jereme']['user'], $this->fixture['project']->id);

        $this->assertSame($type, $notice['type'] ?? null);
        $this->assertStringContainsString($contains, $notice['message']);
    }

    private function jeremeAddsNote(int $departmentId, string $text)
    {
        // Each save is its own request in the app; drop the per-request grant memo.
        $this->app->forgetScopedInstances();

        return Livewire::actingAs($this->fixture['jereme']['user'])
            ->test(NotesSection::class, $this->notesProps($departmentId))
            ->set('departmentNote', $text)
            ->call('save');
    }

    public function test_mention_email_carries_a_signed_link_and_access_defaults_to_seven_days(): void
    {
        $link = $this->mentionJereme();

        $this->assertStringContainsString('/projects/mention-link/', $link);
        $this->assertStringContainsString('signature=', $link);
        // The expiry lives on the mention only, so it can be changed after the email went.
        $this->assertStringNotContainsString('expires=', $link);

        $mention = NotesMention::where('user_id', $this->fixture['jereme']['user']->id)->firstOrFail();
        $this->assertTrue($mention->edit_expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
        $this->assertNull($mention->edit_link_opened_at);
    }

    public function test_opening_the_link_lets_the_mentioned_user_add_notes_in_their_own_lane_only(): void
    {
        $link = $this->mentionJereme();

        // Mentioned but the link not opened yet: Engineering is still read-only.
        $this->jeremeAddsNote(self::ENGINEERING, 'Too early')->assertHasErrors('departmentNote');

        $this->actingAs($this->fixture['jereme']['user'])->get($link)
            ->assertRedirect(route('projects.show', ['project' => $this->fixture['project']->id, 'mention' => $this->firstMentionId(), 'department' => self::ENGINEERING]));
        $this->assertNotice('info', 'Engineering');

        $this->jeremeAddsNote(self::ENGINEERING, 'Revised plan set uploaded')->assertHasNoErrors();

        // Filed under Engineering, against Engineering's own stint, and the project did not move.
        $this->assertDatabaseHas('department_notes', [
            'project_id' => $this->fixture['project']->id,
            'department_id' => self::ENGINEERING,
            'task_id' => $this->fixture['engineeringTask']->id,
            'notes' => 'Revised plan set uploaded',
        ]);
        $this->assertSame(self::INSTALLATION, (int) $this->fixture['project']->fresh()->department_id);

        // Not a department Jereme belongs to: still read-only.
        $this->jeremeAddsNote(self::DEAL_REVIEW, 'Not my lane')->assertHasErrors('departmentNote');
        $this->assertSame(0, DepartmentNote::where('department_id', self::DEAL_REVIEW)->count());
    }

    public function test_opening_the_link_lets_the_mentioned_user_upload_files_in_their_own_lane(): void
    {
        $link = $this->mentionJereme();
        $jereme = $this->fixture['jereme']['user'];
        $props = [
            'projectId' => $this->fixture['project']->id,
            'taskId' => $this->fixture['installationTask']->id,
            'departmentId' => self::ENGINEERING,
            'projectDepartmentId' => self::INSTALLATION,
            'ghost' => '',
            'viewSource' => 'crm',
        ];

        Livewire::actingAs($jereme)->test(EnhancedFilesSection::class, $props)
            ->set('files', [UploadedFile::fake()->create('early.pdf', 10, 'application/pdf')])
            ->call('save')
            ->assertHasErrors('files');
        $this->assertSame(0, ProjectFile::count());

        $this->actingAs($jereme)->get($link);

        Livewire::actingAs($jereme)->test(EnhancedFilesSection::class, $props)
            ->set('files', [UploadedFile::fake()->create('plan set.pdf', 10, 'application/pdf')])
            ->call('save')
            ->assertHasNoErrors();

        $file = ProjectFile::firstOrFail();
        $this->assertSame(self::ENGINEERING, (int) $file->department_id);
        $this->assertSame($this->fixture['engineeringTask']->id, (int) $file->task_id);
    }

    public function test_the_access_ends_after_seven_days_and_an_expired_link_says_so(): void
    {
        $link = $this->mentionJereme();
        $jereme = $this->fixture['jereme']['user'];

        $this->actingAs($jereme)->get($link);
        $this->jeremeAddsNote(self::ENGINEERING, 'Within the week')->assertHasNoErrors();

        $this->travel(8)->days();

        $this->jeremeAddsNote(self::ENGINEERING, 'After the week')->assertHasErrors('departmentNote');

        $this->actingAs($jereme)->get($link)
            ->assertRedirect(route('projects.show', ['project' => $this->fixture['project']->id, 'mention' => $this->firstMentionId()]));
        $this->assertNotice('warning', 'expired');
    }

    public function test_the_link_works_only_for_the_mentioned_user_and_cannot_be_altered(): void
    {
        $link = $this->mentionJereme();

        $this->actingAs($this->fixture['installer']['user'])->get($link)->assertForbidden();

        $jereme = $this->fixture['jereme']['user'];

        // An added parameter, or the link pointed at another mention, breaks the signature.
        $this->actingAs($jereme)->get($link . '&expires=' . now()->addYear()->timestamp)->assertForbidden();

        $this->mentionJereme();
        $second = NotesMention::latest('id')->firstOrFail();
        $this->actingAs($jereme)
            ->get(preg_replace('#/mention-link/\d+#', '/mention-link/' . $second->id, $link))
            ->assertForbidden();

        $this->assertSame(0, NotesMention::whereNotNull('edit_link_opened_at')->count());

        // ?mention= of someone else's mention words nothing.
        $this->assertNull(app(MentionLaneEditService::class)
            ->noticeFor($this->firstMentionId(), $this->fixture['installer']['user'], $this->fixture['project']->id));
    }

    public function test_mention_edit_days_comes_from_the_env_setting(): void
    {
        config(['mentions.edit_days' => 3]);

        $this->mentionJereme();

        $expiresAt = NotesMention::firstOrFail()->edit_expires_at;
        $this->assertTrue($expiresAt->between(now()->addDays(3)->subMinute(), now()->addDays(3)->addMinute()));
    }

    public function test_the_command_ends_access_from_an_already_sent_link(): void
    {
        $link = $this->mentionJereme();
        $jereme = $this->fixture['jereme']['user'];
        $this->actingAs($jereme)->get($link);
        $this->jeremeAddsNote(self::ENGINEERING, 'Before')->assertHasNoErrors();

        $this->artisan('mentions:expiry', ['action' => 'end', '--user' => $jereme->id])->assertSuccessful();
        $this->travel(1)->seconds();

        $this->jeremeAddsNote(self::ENGINEERING, 'After')->assertHasErrors('departmentNote');
        $this->actingAs($jereme)->get($link)->assertRedirect(route('projects.show', ['project' => $this->fixture['project']->id, 'mention' => $this->firstMentionId()]));
        $this->assertNotice('warning', 'expired');
    }

    public function test_the_command_extends_open_access_and_can_reopen_expired_ones(): void
    {
        $link = $this->mentionJereme();
        $jereme = $this->fixture['jereme']['user'];
        $this->actingAs($jereme)->get($link);

        $this->artisan('mentions:expiry', ['action' => 'extend', '--days' => 5])->assertSuccessful();

        // 7 + 5 days: still open on day 10, closed on day 13.
        $this->travel(10)->days();
        $this->jeremeAddsNote(self::ENGINEERING, 'Day ten')->assertHasNoErrors();
        $this->travel(3)->days();
        $this->jeremeAddsNote(self::ENGINEERING, 'Day thirteen')->assertHasErrors('departmentNote');

        // Expired ones are left alone unless asked, then reopen from now.
        $this->artisan('mentions:expiry', ['action' => 'extend', '--days' => 2])->assertSuccessful();
        $this->jeremeAddsNote(self::ENGINEERING, 'Still closed')->assertHasErrors('departmentNote');

        $this->artisan('mentions:expiry', ['action' => 'extend', '--days' => 2, '--include-expired' => true])->assertSuccessful();
        $this->jeremeAddsNote(self::ENGINEERING, 'Reopened')->assertHasNoErrors();
        $this->actingAs($jereme)->get($link)->assertRedirect(route('projects.show', ['project' => $this->fixture['project']->id, 'mention' => $this->firstMentionId(), 'department' => self::ENGINEERING]));
        $this->assertNotice('info', 'Engineering');
    }

    public function test_a_tampered_department_is_refused_on_the_server_for_anyone_else(): void
    {
        // The installer was never mentioned: only Installation is open to them,
        // whatever departmentId the browser sends.
        Livewire::actingAs($this->fixture['installer']['user'])
            ->test(NotesSection::class, $this->notesProps(self::ENGINEERING))
            ->set('departmentNote', 'Sneaky')
            ->call('save')
            ->assertHasErrors('departmentNote');

        Livewire::actingAs($this->fixture['installer']['user'])
            ->test(NotesSection::class, $this->notesProps(self::INSTALLATION))
            ->set('departmentNote', 'Own lane')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['Own lane'], DepartmentNote::pluck('notes')->all());
    }
}
