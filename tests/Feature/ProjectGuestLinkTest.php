<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Department;
use App\Models\DepartmentNote;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectGuestLink;
use App\Models\SubContractor;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use App\Notifications\ProjectGuestLinkNotification;
use App\Services\ProjectGuestLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Guest links: a read-only link to one project's notes, department fields and
 * files for someone without a CRM user.
 */
class ProjectGuestLinkTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        UserType::firstOrCreate(['name' => 'Admin']);
        Permission::firstOrCreate(['name' => 'Project Guest Links', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Super Admin']);
        $this->admin = User::factory()->create(['user_type_id' => 1, 'name' => 'Office Admin']);
        $this->admin->assignRole('Super Admin');

        Department::create(['id' => 4, 'name' => 'Permitting']);
        Department::create(['id' => 5, 'name' => 'Installation']);
        Department::create(['id' => 9, 'name' => 'Archived']);
        SubDepartment::create(['id' => 12, 'department_id' => 5, 'name' => 'Install Not Scheduled']);

        $subContractor = SubContractor::create(['name' => 'Hidden Crew LLC']);

        $customer = Customer::create([
            'first_name' => 'Guest',
            'last_name' => 'Owner',
            'street' => '12 Sun St',
            'city' => 'Tempe',
            'state' => 'AZ',
            'zipcode' => '85281',
            'phone' => '(480) 555-0199',
            'email' => 'owner.private@example.com',
            'sub_contractor_id' => $subContractor->id,
        ]);

        $this->project = Project::create([
            'customer_id' => $customer->id,
            'project_name' => 'Guest-Owner',
            'code' => '3001',
            'department_id' => 5,
            'sub_department_id' => 12,
            'permitting_submittion_date' => '2026-11-02',
            'actual_permit_fee' => '987.65',
            'solar_install_date' => '2026-12-01',
            'monitoring_link' => 'monitor.example.com/site/1',
        ]);

        Task::create(['project_id' => $this->project->id, 'employee_id' => 1, 'department_id' => 4, 'sub_department_id' => 12, 'status' => 'Completed']);
        $task = Task::create(['project_id' => $this->project->id, 'employee_id' => 1, 'department_id' => 5, 'sub_department_id' => 12, 'status' => 'In-Progress']);

        DepartmentNote::create(['project_id' => $this->project->id, 'task_id' => $task->id, 'department_id' => 5, 'user_id' => $this->admin->id, 'notes' => 'Bring the long ladder.']);

        Storage::disk('public')->put('projects/111_plan.pdf', 'PDF-BYTES');
        ProjectFile::create(['project_id' => $this->project->id, 'task_id' => $task->id, 'department_id' => 5, 'filename' => '111_plan.pdf', 'header_text' => 'Plan set.pdf']);
    }

    private function makeLink(array $attributes = []): array
    {
        $link = app(ProjectGuestLinkService::class)->create($this->project, $this->admin, 'Roof Crew', 30);
        $link->update($attributes);

        return [$link, $link->token()];
    }

    public function test_the_guest_page_shows_notes_fields_and_files_read_only(): void
    {
        [, $token] = $this->makeLink();

        $response = $this->get(route('guest.project', $token));

        $response->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Guest-Owner')
            ->assertSee('12 Sun St')
            ->assertSee('Bring the long ladder.')
            ->assertSee('Office Admin')
            ->assertSee('Permit Submission Date')
            ->assertSee('Nov 2, 2026')
            ->assertSee('Solar Install Date')
            ->assertSee('https://monitor.example.com/site/1', false)
            ->assertSee('Plan set.pdf')
            ->assertSee('Permitting')
            // Never shown to a guest.
            ->assertDontSee('987.65')
            ->assertDontSee('Actual Permit Fee')
            ->assertDontSee('Hidden Crew LLC')
            ->assertDontSee('Sub-Contractor')
            ->assertDontSee('(480) 555-0199')
            ->assertDontSee('owner.private@example.com')
            ->assertDontSee('Archived')
            // Nothing to submit, nothing to edit.
            ->assertDontSee('<form', false)
            ->assertDontSee('wire:', false);
    }

    public function test_each_open_is_counted_and_logged(): void
    {
        [$link, $token] = $this->makeLink();

        $this->get(route('guest.project', $token))->assertOk();
        $this->get(route('guest.project', $token))->assertOk();

        $this->assertSame(2, $link->fresh()->open_count);
        $this->assertNotNull($link->fresh()->last_opened_at);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'guest_link', 'event' => 'guest_open', 'subject_id' => $this->project->id]);
    }

    public function test_a_bad_revoked_or_expired_link_answers_404(): void
    {
        $this->get(route('guest.project', str_repeat('x', 48)))->assertNotFound()->assertSee('This link is not available');

        [$revoked, $revokedToken] = $this->makeLink();
        app(ProjectGuestLinkService::class)->revoke($revoked, $this->admin);
        $this->get(route('guest.project', $revokedToken))->assertNotFound();

        [, $expiredToken] = $this->makeLink(['expires_at' => now()->subMinute()]);
        $this->get(route('guest.project', $expiredToken))->assertNotFound();

        [, $deletedProjectToken] = $this->makeLink();
        $this->project->delete();
        $this->get(route('guest.project', $deletedProjectToken))->assertNotFound();
    }

    public function test_a_link_without_expiry_keeps_working(): void
    {
        [, $token] = $this->makeLink(['expires_at' => null]);

        $this->travel(2)->years();

        $this->get(route('guest.project', $token))->assertOk();
    }

    public function test_files_open_only_for_this_projects_link(): void
    {
        [$link, $token] = $this->makeLink();
        $file = ProjectFile::first();

        $response = $this->get(route('guest.project.file', ['token' => $token, 'file' => $file->id]));
        $response->assertOk();
        $this->assertStringContainsString('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('activity_log', ['event' => 'guest_file', 'subject_id' => $this->project->id]);

        // Another project's file is not found through this link.
        $other = Project::create(['customer_id' => $this->project->customer_id, 'project_name' => 'Other', 'code' => '3002', 'department_id' => 5, 'sub_department_id' => 12]);
        Storage::disk('public')->put('projects/222_other.pdf', 'OTHER');
        $otherFile = ProjectFile::create(['project_id' => $other->id, 'task_id' => 1, 'department_id' => 5, 'filename' => '222_other.pdf']);
        $this->get(route('guest.project.file', ['token' => $token, 'file' => $otherFile->id]))->assertNotFound();

        // A deleted file, and any file once the link is revoked.
        app(ProjectGuestLinkService::class)->revoke($link, $this->admin);
        $this->get(route('guest.project.file', ['token' => $token, 'file' => $file->id]))->assertNotFound();
    }

    public function test_staff_create_a_link_and_can_email_it(): void
    {
        Notification::fake();

        $this->actingAs($this->admin)
            ->post(route('projects.guest-links.store', $this->project), ['guest_name' => 'Roof Crew', 'expires_in' => 30, 'email' => 'crew@example.net'])
            ->assertRedirect(route('projects.show', $this->project));

        $link = ProjectGuestLink::firstOrFail();
        $this->assertSame('Roof Crew', $link->guest_name);
        $this->assertTrue($link->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $this->assertSame('crew@example.net', $link->last_sent_to);
        // The token is never stored in plain text.
        $this->assertNotSame($link->token(), $link->token_hash);
        $this->assertDatabaseMissing('project_guest_links', ['token_hash' => $link->token()]);

        Notification::assertSentOnDemand(
            ProjectGuestLinkNotification::class,
            function (ProjectGuestLinkNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($link) {
                $mail = $notification->toMail($notifiable);

                return $notifiable->routes['mail'] === 'crew@example.net'
                    && str_contains(implode(' ', $mail->viewData), route('guest.project', $link->token()));
            }
        );
    }

    public function test_the_email_escapes_typed_names(): void
    {
        $link = app(ProjectGuestLinkService::class)->create($this->project, $this->admin, '<b>Crew</b>', 7);

        $mail = (new ProjectGuestLinkNotification($link, 'Office Admin'))->toMail(new AnonymousNotifiable);

        $this->assertStringNotContainsString('<b>Crew</b>', $mail->viewData['body']);
        $this->assertStringContainsString('&lt;b&gt;Crew&lt;/b&gt;', $mail->viewData['body']);
    }

    public function test_staff_email_and_revoke_an_existing_link(): void
    {
        Notification::fake();
        [$link] = $this->makeLink();

        $this->actingAs($this->admin)
            ->post(route('projects.guest-links.send', $link), ['email' => 'second@example.net'])
            ->assertRedirect(route('projects.show', $this->project));
        Notification::assertSentOnDemandTimes(ProjectGuestLinkNotification::class, 1);

        $this->actingAs($this->admin)->post(route('projects.guest-links.revoke', $link))->assertRedirect();
        $this->assertTrue($link->fresh()->isRevoked());

        // A revoked link is not sent again.
        $this->actingAs($this->admin)->post(route('projects.guest-links.send', $link), ['email' => 'third@example.net']);
        Notification::assertSentOnDemandTimes(ProjectGuestLinkNotification::class, 1);
    }

    public function test_only_users_with_the_permission_who_can_see_the_project_manage_links(): void
    {
        $plain = User::factory()->create(['user_type_id' => 2]);
        $plain->assignRole(Role::firstOrCreate(['name' => 'Employee']));

        $this->actingAs($plain)
            ->post(route('projects.guest-links.store', $this->project), ['expires_in' => 30])
            ->assertForbidden();

        // The permission alone is not enough: the project must be one they can open.
        $plain->givePermissionTo('Project Guest Links');
        $this->actingAs($plain)
            ->post(route('projects.guest-links.store', $this->project), ['expires_in' => 30])
            ->assertForbidden();

        $this->assertDatabaseCount('project_guest_links', 0);
    }

    public function test_the_expiry_must_be_one_of_the_offered_choices(): void
    {
        $this->actingAs($this->admin)
            ->post(route('projects.guest-links.store', $this->project), ['expires_in' => 3650])
            ->assertSessionHasErrors('expires_in');
    }

    public function test_a_mail_failure_keeps_the_link_and_warns(): void
    {
        $this->mock(ProjectGuestLinkService::class, function ($mock) {
            $mock->shouldReceive('create')->andReturnUsing(fn ($project, $user, $name, $days) => (new ProjectGuestLinkService)->create($project, $user, $name, $days));
            $mock->shouldReceive('send')->andThrow(new \RuntimeException('SMTP down'));
        });

        $this->actingAs($this->admin)
            ->post(route('projects.guest-links.store', $this->project), ['expires_in' => 7, 'email' => 'crew@example.net'])
            ->assertRedirect(route('projects.show', $this->project))
            ->assertSessionHas('guest_link_notice', fn ($notice) => $notice['type'] === 'warning');

        $this->assertDatabaseCount('project_guest_links', 1);
    }
}
