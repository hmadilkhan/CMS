<?php

namespace Tests\Feature;

use App\Jobs\SendNtpSubmittalReadyEmailJob;
use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\User;
use App\Notifications\NtpSubmittalReadyNotification;
use App\Services\ProjectDateChangeNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Entering a project's Permit Approval Date for the first time emails every
 * Funding Manager: "Project Ready for NTP Submittal - <project>".
 */
class NtpSubmittalReadyEmailTest extends TestCase
{
    use RefreshDatabase;

    private function fundingManager(array $attributes = []): User
    {
        $user = User::factory()->create(['email_preference' => 1, ...$attributes]);
        $user->assignRole(Role::firstOrCreate(['name' => 'Funding Manager']));

        return $user;
    }

    private function project(): Project
    {
        Department::firstOrCreate(['id' => 4], ['name' => 'Permitting']);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 4, 'name' => 'Permit Submitted']);

        $customer = Customer::create([
            'first_name' => 'Ntp',
            'last_name' => 'Customer',
            'street' => '1 Permit Way',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '555-444-4444',
            'email' => 'ntp.customer@example.com',
            'sales_partner_id' => SalesPartner::create(['name' => 'Ntp Partner'])->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 12,
            'inverter_qty' => 1,
        ]);

        CustomerFinance::create([
            'customer_id' => $customer->id,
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

        return Project::create([
            'customer_id' => $customer->id,
            'department_id' => 4,
            'sub_department_id' => 1,
            'project_name' => 'Ntp-Customer - 12 Main St',
            'code' => '9301',
            'budget' => 30000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);
    }

    private function enterPermitDate(Project $project, ?string $before, ?string $after): void
    {
        app(ProjectDateChangeNotifier::class)->notify(
            $project,
            ['permitting_approval_date' => $before],
            ['permitting_approval_date' => $after]
        );
    }

    public function test_a_first_permit_approval_date_emails_every_funding_manager(): void
    {
        Queue::fake();
        $first = $this->fundingManager();
        $second = $this->fundingManager();
        $notFunding = User::factory()->create(['email_preference' => 1]);

        // No sales person on this project: the Funding Managers still hear.
        $this->enterPermitDate($this->project(), null, '2026-12-03');

        Queue::assertPushed(SendNtpSubmittalReadyEmailJob::class, 2);
        Queue::assertPushed(SendNtpSubmittalReadyEmailJob::class, fn ($job) => $job->user->is($first));
        Queue::assertPushed(SendNtpSubmittalReadyEmailJob::class, fn ($job) => $job->user->is($second));
        Queue::assertNotPushed(SendNtpSubmittalReadyEmailJob::class, fn ($job) => $job->user->is($notFunding));
    }

    public function test_a_revised_removed_or_unchanged_date_sends_nothing(): void
    {
        Queue::fake();
        $this->fundingManager();
        $project = $this->project();

        $this->enterPermitDate($project, '2026-12-01', '2026-12-03');
        $this->enterPermitDate($project, '2026-12-03', null);
        $this->enterPermitDate($project, '2026-12-03', '2026-12-03');

        Queue::assertNotPushed(SendNtpSubmittalReadyEmailJob::class);
    }

    public function test_another_date_sends_nothing(): void
    {
        Queue::fake();
        $this->fundingManager();

        app(ProjectDateChangeNotifier::class)->notify(
            $this->project(),
            ['pto_approval_date' => null],
            ['pto_approval_date' => '2026-12-03']
        );

        Queue::assertNotPushed(SendNtpSubmittalReadyEmailJob::class);
    }

    public function test_the_email_reads_as_the_client_asked(): void
    {
        $fundingManager = $this->fundingManager();
        $mail = (new NtpSubmittalReadyNotification($this->project()))->toMail($fundingManager);

        $this->assertSame('Project Ready for NTP Submittal - Ntp-Customer - 12 Main St', $mail->subject);
        $this->assertStringContainsString(
            'Ntp-Customer - 12 Main St is ready for NTP submittal - Prepaid PPA',
            $mail->viewData['body']
        );
    }

    public function test_a_funding_manager_who_switched_it_off_gets_no_mail(): void
    {
        $optedOut = $this->fundingManager(['email_opt_outs' => ['ntp_submittal_ready']]);
        $masterOff = $this->fundingManager(['email_preference' => 0]);
        $notification = new NtpSubmittalReadyNotification($this->project());

        $this->assertSame([], $notification->via($optedOut));
        $this->assertSame([], $notification->via($masterOff));
        $this->assertSame(['mail'], $notification->via($this->fundingManager()));
    }
}
