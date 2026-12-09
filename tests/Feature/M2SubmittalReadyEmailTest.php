<?php

namespace Tests\Feature;

use App\Jobs\SendM1SubmittalReadyEmailJob;
use App\Jobs\SendM2SubmittalReadyEmailJob;
use App\Jobs\SendProjectDateUpdatedEmailJob;
use App\Livewire\Project\ProjectFields\EditFields;
use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\User;
use App\Notifications\M2SubmittalReadyNotification;
use App\Services\ProjectDateChangeNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Entering a project's PTO Approval Date for the first time emails every
 * Funding Manager: "Project Ready for M2 Submittal - <project>".
 */
class M2SubmittalReadyEmailTest extends TestCase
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
        Department::firstOrCreate(['id' => 7], ['name' => 'PTO']);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 7, 'name' => 'PTO Submitted']);

        $customer = Customer::create([
            'first_name' => 'Mtwo',
            'last_name' => 'Customer',
            'street' => '1 Activation Way',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '555-444-4444',
            'email' => 'm2.customer@example.com',
            'sales_partner_id' => SalesPartner::create(['name' => 'M2 Partner'])->id,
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
            'department_id' => 7,
            'sub_department_id' => 1,
            'project_name' => 'Mtwo-Customer - 12 Main St',
            'code' => '9303',
            'budget' => 30000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);
    }

    private function enterPtoDate(Project $project, ?string $before, ?string $after): void
    {
        app(ProjectDateChangeNotifier::class)->notify(
            $project,
            ['pto_approval_date' => $before],
            ['pto_approval_date' => $after]
        );
    }

    public function test_a_first_pto_approval_date_emails_every_funding_manager(): void
    {
        Queue::fake();
        $first = $this->fundingManager();
        $second = $this->fundingManager();
        $notFunding = User::factory()->create(['email_preference' => 1]);

        $this->enterPtoDate($this->project(), null, '2026-12-09');

        Queue::assertPushed(SendM2SubmittalReadyEmailJob::class, 2);
        Queue::assertPushed(SendM2SubmittalReadyEmailJob::class, fn ($job) => $job->user->is($first));
        Queue::assertPushed(SendM2SubmittalReadyEmailJob::class, fn ($job) => $job->user->is($second));
        Queue::assertNotPushed(SendM2SubmittalReadyEmailJob::class, fn ($job) => $job->user->is($notFunding));
        Queue::assertNotPushed(SendM1SubmittalReadyEmailJob::class);
    }

    public function test_a_revised_removed_or_unchanged_date_sends_nothing(): void
    {
        Queue::fake();
        $this->fundingManager();
        $project = $this->project();

        $this->enterPtoDate($project, '2026-12-01', '2026-12-09');
        $this->enterPtoDate($project, '2026-12-09', null);
        $this->enterPtoDate($project, '2026-12-09', '2026-12-09');

        Queue::assertNotPushed(SendM2SubmittalReadyEmailJob::class);
    }

    public function test_the_system_activation_date_no_longer_sends_it(): void
    {
        Queue::fake();
        $this->fundingManager();

        app(ProjectDateChangeNotifier::class)->notify(
            $this->project(),
            ['system_activation_date' => null],
            ['system_activation_date' => '2026-12-09']
        );

        Queue::assertNotPushed(SendM2SubmittalReadyEmailJob::class);
    }

    public function test_the_sales_person_still_gets_their_pto_email(): void
    {
        Queue::fake();
        $this->fundingManager();
        $project = $this->project();
        $project->update(['sales_partner_user_id' => User::factory()->create()->id]);

        $this->enterPtoDate($project->refresh(), null, '2026-12-09');

        Queue::assertPushed(SendM2SubmittalReadyEmailJob::class, 1);
        Queue::assertPushed(SendProjectDateUpdatedEmailJob::class, 1);
    }

    public function test_saving_the_date_on_the_project_page_sends_it(): void
    {
        Queue::fake();
        $this->fundingManager();
        $project = $this->project();
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin']));

        Livewire::actingAs($admin)
            ->test(EditFields::class, ['project' => $project])
            ->set('pto_approval_date', '2026-12-09')
            ->call('updateProjectFields')
            ->assertSet('messageType', 'success');

        Queue::assertPushed(SendM2SubmittalReadyEmailJob::class, 1);

        // Saving the form again re-sends the same date: no second email.
        Livewire::actingAs($admin)
            ->test(EditFields::class, ['project' => $project->refresh()])
            ->call('updateProjectFields');

        Queue::assertPushed(SendM2SubmittalReadyEmailJob::class, 1);
    }

    public function test_the_email_reads_as_the_client_asked(): void
    {
        $fundingManager = $this->fundingManager();
        $mail = (new M2SubmittalReadyNotification($this->project()))->toMail($fundingManager);

        $this->assertSame('Project Ready for M2 Submittal - Mtwo-Customer - 12 Main St', $mail->subject);
        $this->assertStringContainsString(
            'Mtwo-Customer - 12 Main St is ready for M2 submittal - Prepaid PPA',
            $mail->viewData['body']
        );
    }

    public function test_a_funding_manager_who_switched_it_off_gets_no_mail(): void
    {
        $optedOut = $this->fundingManager(['email_opt_outs' => ['m2_submittal_ready']]);
        $masterOff = $this->fundingManager(['email_preference' => 0]);
        $notification = new M2SubmittalReadyNotification($this->project());

        $this->assertSame([], $notification->via($optedOut));
        $this->assertSame([], $notification->via($masterOff));
        $this->assertSame(['mail'], $notification->via($this->fundingManager()));
    }
}
