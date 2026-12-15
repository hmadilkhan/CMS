<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectFollowUp;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\User;
use App\Notifications\DailyFollowUpsNotification;
use App\Services\DailyFollowUpDigestService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The 6 AM "Daily Follow Ups" email: each employee's open follow ups due that
 * day and overdue (never later ones); no email when there are none, or when
 * the employee switched it off on their profile.
 */
class DailyFollowUpDigestTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-15';

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Department::firstOrCreate(['id' => 4], ['name' => 'Permitting']);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 4, 'name' => 'Plan Check']);

        $customer = Customer::create([
            'first_name' => 'Daniel',
            'last_name' => 'Reyes',
            'street' => '1 Maple Ct',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '(555) 444-4444',
            'email' => 'daniel.reyes@example.com',
            'sales_partner_id' => SalesPartner::create(['name' => 'Digest Partner'])->id,
            'sold_date' => self::DAY,
            'panel_qty' => 12,
            'inverter_qty' => 1,
        ]);

        $this->project = Project::create([
            'customer_id' => $customer->id,
            'department_id' => 4,
            'sub_department_id' => 1,
            'project_name' => 'Daniel-Reyes - Maple Ct',
            'code' => '1592',
            'budget' => 30000,
            'start_date' => self::DAY,
            'end_date' => self::DAY,
        ]);
    }

    private function employee(string $name, array $userAttributes = []): Employee
    {
        $user = User::factory()->create(['name' => $name, 'email_preference' => 1, ...$userAttributes]);

        return Employee::create([
            'name' => $name,
            'code' => 'E-'.$user->id,
            'email' => $user->email,
            'phone' => '555',
            'user_id' => $user->id,
        ]);
    }

    private function followUp(Employee $employee, string $date, string $notes, string $status = 'Pending', ?Project $project = null): ProjectFollowUp
    {
        return ProjectFollowUp::create([
            'project_id' => ($project ?? $this->project)->id,
            'employee_id' => $employee->id,
            'department_id' => 4,
            'sub_department_id' => 1,
            'follow_up_date' => $date,
            'notes' => $notes,
            'status' => $status,
        ]);
    }

    public function test_an_employee_gets_todays_and_overdue_follow_ups_but_not_later_ones(): void
    {
        Notification::fake();
        $sarah = $this->employee('Sarah Digest');
        $this->followUp($sarah, self::DAY, 'Call the city about plan check');
        $this->followUp($sarah, '2026-12-11', 'Chase the AHJ');
        $this->followUp($sarah, '2026-12-16', 'Tomorrow task');
        $this->followUp($sarah, '2026-12-10', 'Already done', 'Resolved');

        $this->artisan('followups:daily-digest', ['--date' => self::DAY])->assertSuccessful();

        Notification::assertSentTo($sarah->user, DailyFollowUpsNotification::class, function ($notification) use ($sarah) {
            $mail = $notification->toMail($sarah->user);
            $html = implode('', $mail->viewData);

            $this->assertSame('Your follow ups for Tuesday, Dec 15 (2)', $mail->subject);
            $this->assertStringContainsString('Due today (1)', $html);
            $this->assertStringContainsString('Overdue (1)', $html);
            $this->assertStringContainsString('Call the city about plan check', $html);
            $this->assertStringContainsString('Dec 11 (4 days ago)', $html);
            $this->assertStringContainsString('#1592 · Daniel-Reyes - Maple Ct', $html);
            $this->assertStringContainsString('Permitting › Plan Check', $html);
            $this->assertStringContainsString(route('projects.show', $this->project->id), $html);
            $this->assertStringContainsString(route('profile.edit'), $html);
            $this->assertStringNotContainsString('Tomorrow task', $html);
            $this->assertStringNotContainsString('Already done', $html);

            // The Markdown mail layout must keep the tables as HTML, not code.
            $rendered = (string) $mail->render();
            $this->assertMatchesRegularExpression('/<table style="[^"]*width: 100%; border-collapse: collapse/', $rendered);
            $this->assertStringContainsString('Chase the AHJ', $rendered);
            $this->assertStringNotContainsString('<code>', $rendered);
            $this->assertStringNotContainsString('&lt;table', $rendered);

            return true;
        });
    }

    public function test_no_email_without_an_open_follow_up_due_by_the_day(): void
    {
        Notification::fake();
        $future = $this->employee('Only Future');
        $this->followUp($future, '2026-12-20', 'Later');
        $resolved = $this->employee('Only Resolved');
        $this->followUp($resolved, self::DAY, 'Done', 'Resolved');

        $this->artisan('followups:daily-digest', ['--date' => self::DAY])->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_switched_off_on_the_profile_means_no_email(): void
    {
        Notification::fake();
        $off = $this->employee('Opted Out', ['email_opt_outs' => [DailyFollowUpDigestService::TEMPLATE]]);
        $this->followUp($off, self::DAY, 'Something');
        $masterOff = $this->employee('Master Off', ['email_preference' => 0]);
        $this->followUp($masterOff, self::DAY, 'Something else');
        $on = $this->employee('Still On');
        $this->followUp($on, self::DAY, 'Mine');

        $this->artisan('followups:daily-digest', ['--date' => self::DAY])->assertSuccessful();

        Notification::assertSentTo($on->user, DailyFollowUpsNotification::class);
        Notification::assertNotSentTo([$off->user, $masterOff->user], DailyFollowUpsNotification::class);
    }

    public function test_a_deleted_project_is_left_out(): void
    {
        Notification::fake();
        $emp = $this->employee('Deleted Project Owner');
        $this->followUp($emp, self::DAY, 'Gone');
        $this->project->delete();

        $this->artisan('followups:daily-digest', ['--date' => self::DAY])->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_dry_run_lists_and_sends_nothing(): void
    {
        Notification::fake();
        $emp = $this->employee('Dry Run Person');
        $this->followUp($emp, self::DAY, 'Something');

        $this->artisan('followups:daily-digest', ['--date' => self::DAY, '--dry-run' => true])
            ->expectsOutputToContain('[dry run]')
            ->expectsOutputToContain('would send')
            ->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_a_bad_date_is_refused(): void
    {
        $this->artisan('followups:daily-digest', ['--date' => '15-12-2026'])->assertFailed();
    }

    public function test_notes_are_escaped_in_the_email(): void
    {
        Notification::fake();
        $emp = $this->employee('Escape Check');
        $this->followUp($emp, self::DAY, "<script>alert(1)</script>\nsecond line");

        $this->artisan('followups:daily-digest', ['--date' => self::DAY])->assertSuccessful();

        Notification::assertSentTo($emp->user, DailyFollowUpsNotification::class, function ($notification) use ($emp) {
            $html = implode('', $notification->toMail($emp->user)->viewData);
            $this->assertStringNotContainsString('<script>', $html);
            $this->assertStringContainsString('&lt;script&gt;', $html);
            $this->assertStringContainsString('<br>second line', $html);

            return true;
        });
    }

    public function test_it_runs_at_6_am_pacific(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command ?? '', 'followups:daily-digest'));

        $this->assertNotNull($event);
        $this->assertSame('0 6 * * *', $event->expression);
        $this->assertSame('America/Los_Angeles', $event->timezone);
    }

    public function test_the_switch_is_on_the_profile_and_on_by_default(): void
    {
        $user = User::factory()->create(['email_preference' => 1]);

        $this->assertTrue($user->wantsEmail(DailyFollowUpDigestService::TEMPLATE));

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Daily Follow Ups (6 AM)');
    }
}
