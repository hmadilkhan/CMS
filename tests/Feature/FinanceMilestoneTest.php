<?php

namespace Tests\Feature;

use App\Models\AccountTransaction;
use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\FinanceOption;
use App\Models\FinanceOptionMilestone;
use App\Models\Payee;
use App\Models\Project;
use App\Models\ProjectFinanceMilestoneEvent;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use App\Models\Zone;
use App\Services\FinanceMilestoneService;
use App\Services\ZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Finance option milestones as editable rows: any trigger (project date, a
 * zone's approval date, a zone move), any base (contract, customer portion,
 * Solar / Battery TPO credit), any payee.
 */
class FinanceMilestoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function superAdmin(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);

        $user = User::factory()->create(['user_type_id' => 1]);
        Role::firstOrCreate(['name' => 'Super Admin']);
        $user->assignRole('Super Admin');

        return $user;
    }

    private function fundingManager(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);

        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Funding Manager']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View Zones']));
        $user->assignRole($role);

        return $user;
    }

    private function zone(string $slug): Zone
    {
        return Zone::where('slug', $slug)->firstOrFail();
    }

    private function financeOption(array $milestones): FinanceOption
    {
        $option = FinanceOption::create([
            'name' => 'Wheelhouse Credit Union',
            'loan_id' => 0,
            'holdback' => 0,
            'dollar_watt_value' => 0,
            'pto_restriction' => 0,
            'no_of_days' => 0,
            'uses_tpo_split' => true,
            'milestone_enabled' => 1,
        ]);

        foreach ($milestones as $index => $milestone) {
            $option->milestones()->create($milestone + [
                'key' => 'm_'.$index,
                'sort_order' => $index + 1,
                'is_active' => true,
                'payee' => 'customer',
            ]);
        }

        return $option;
    }

    private function project(FinanceOption $option): Project
    {
        Department::firstOrCreate(['id' => 1], ['name' => 'Deal Review']);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 1, 'name' => 'New Deals']);

        $customer = Customer::create([
            'first_name' => 'Milestone',
            'last_name' => 'Customer',
            'street' => '1 Main St',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '(555) 444-4444',
            'email' => 'milestone.customer@example.com',
            'sales_partner_id' => SalesPartner::create(['name' => 'Milestone Partner'])->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 12,
            'inverter_qty' => 1,
        ]);

        CustomerFinance::create([
            'customer_id' => $customer->id,
            'finance_option_id' => $option->id,
            'contract_amount' => 60000,
            'third_party_credit' => 20000,
            'solar_tpo_credit' => 15000,
            'battery_tpo_credit' => 5000,
            'tpo_split' => true,
            'customer_portion' => 40000,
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
            'department_id' => 1,
            'sub_department_id' => 1,
            'project_name' => 'Milestone Project',
            'code' => '7001',
            'budget' => 60000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        Task::create([
            'project_id' => $project->id,
            'department_id' => 1,
            'sub_department_id' => 1,
            'status' => 'In-Progress',
        ]);

        return $project;
    }

    private function financeOptionPayload(array $milestones): array
    {
        return [
            'name' => 'Dynamic Financing',
            'loan_id' => 0,
            'production_requirements' => 0,
            'dealer_fee' => 0,
            'pto_restriction' => 0,
            'holdback' => 0,
            'milestone_enabled' => 1,
            'milestones_submitted' => 1,
            'milestones' => $milestones,
        ];
    }

    private function row(string $label, string $trigger, string $type, $value, string $base = 'contract_amount', string $payee = 'customer', $id = null): array
    {
        return [
            'id' => $id,
            'label' => $label,
            'trigger' => $trigger,
            'amount_type' => $type,
            'amount_value' => $value,
            'amount_base' => $base,
            'payee' => $payee,
            'is_active' => 1,
        ];
    }

    public function test_the_editor_saves_rows_and_keeps_a_rows_key_when_it_is_edited(): void
    {
        $admin = $this->superAdmin();
        $m1 = $this->zone('m1');

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            $this->row('Deal Review', 'project_created', 'fixed', 1000),
            $this->row('Solar Milestone 1', 'zone_date:'.$m1->id, 'percent', 70, 'solar_tpo_credit', 'others'),
            $this->row('Install', 'project_date:solar_install_date', 'remaining', null),
        ]))->assertSessionHasNoErrors();

        $option = FinanceOption::where('name', 'Dynamic Financing')->firstOrFail();
        $rows = $option->milestones()->get();

        $this->assertSame(['Deal Review', 'Solar Milestone 1', 'Install'], $rows->pluck('label')->all());
        $solar = $rows->firstWhere('label', 'Solar Milestone 1');
        $this->assertSame('zone_date', $solar->trigger_type);
        $this->assertSame($m1->id, (int) $solar->trigger_zone_id);
        $this->assertSame('solar_tpo_credit', $solar->amount_base);
        $this->assertSame('others', $solar->payee);
        $this->assertNull($rows->firstWhere('label', 'Install')->amount_value);

        $dealReview = $rows->firstWhere('label', 'Deal Review');
        $key = $dealReview->key;

        // Edit one, drop one, add one.
        $this->actingAs($admin)->post(route('finance.option.update'), ['id' => $option->id] + $this->financeOptionPayload([
            $this->row('Deal Review Deposit', 'project_created', 'fixed', 1500, 'contract_amount', 'customer', $dealReview->id),
            $this->row('Solar Milestone 1', 'zone_date:'.$m1->id, 'percent', 70, 'solar_tpo_credit', 'others', $solar->id),
            $this->row('Moved into M2', 'zone_entered:'.$this->zone('m2')->id, 'fixed', 250),
        ]))->assertSessionHasNoErrors();

        $dealReview->refresh();
        $this->assertSame($key, $dealReview->key, 'Editing a row must keep its key, or it would fire again.');
        $this->assertSame('Deal Review Deposit', $dealReview->label);
        $this->assertEquals(1500, $dealReview->amount_value);
        $this->assertSoftDeleted(FinanceOptionMilestone::withTrashed()->where('label', 'Install')->first());
        $this->assertSame(3, $option->milestones()->count());
    }

    public function test_the_editor_refuses_a_schedule_that_cannot_add_up(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            $this->row('A', 'project_created', 'remaining', null),
            $this->row('B', 'project_date:solar_install_date', 'remaining', null),
        ]))->assertSessionHasErrors('milestones.1.amount_type');

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            $this->row('A', 'project_created', 'percent', 60),
            $this->row('B', 'project_date:solar_install_date', 'percent', 50),
        ]))->assertSessionHasErrors('milestones');

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            $this->row('A', 'project_date:password', 'fixed', 10),
        ]))->assertSessionHasErrors('milestones.0.trigger');

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            $this->row('A', 'project_created', 'fixed', null),
        ]))->assertSessionHasErrors('milestones.0.amount_value');

        // The same percent on two DIFFERENT bases is fine.
        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            $this->row('A', 'project_created', 'percent', 70, 'solar_tpo_credit'),
            $this->row('B', 'project_created', 'percent', 70, 'battery_tpo_credit'),
        ]))->assertSessionHasNoErrors();
    }

    public function test_a_new_finance_option_without_a_schedule_gets_the_standard_four(): void
    {
        $this->actingAs($this->superAdmin())->post(route('finance.option.store'), [
            'name' => 'Plain Financing',
            'loan_id' => 0,
            'production_requirements' => 0,
            'dealer_fee' => 0,
            'pto_restriction' => 0,
            'holdback' => 0,
            'milestone_enabled' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertSame(
            ['deal_review', 'permit_approval', 'solar_install', 'inspection_approval'],
            FinanceOption::where('name', 'Plain Financing')->firstOrFail()->milestones()->pluck('key')->all()
        );
    }

    public function test_a_tpo_milestone_fires_when_the_m1_approval_date_is_filed(): void
    {
        $m1 = $this->zone('m1');
        $option = $this->financeOption([
            ['label' => 'Solar Milestone 1', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m1->id, 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others'],
            ['label' => 'Battery Milestone 1', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m1->id, 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'battery_tpo_credit', 'payee' => 'others'],
            ['label' => 'Solar Milestone 2', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $this->zone('m2')->id, 'amount_type' => 'percent', 'amount_value' => 30, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others'],
        ]);
        $project = $this->project($option);
        // Since 2026-12-04 the M1 Approval Date is filed from the M2 tab, once
        // the project is in M2. It is still M1's date, so it fires M1's rows.
        $m2 = $this->zone('m2');
        app(ZoneService::class)->move($project, $m2->id);

        $this->actingAs($this->fundingManager())
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $m2->id,
                'zone_m1_approval_date' => '2026-11-10',
            ])
            ->assertOk();

        $this->assertSame('2026-11-10', app(ZoneService::class)->approvalDate($project, $m1));

        $transactions = AccountTransaction::where('project_id', $project->id)->orderBy('id')->get();
        $this->assertSame(['Solar Milestone 1', 'Battery Milestone 1'], $transactions->pluck('milestone')->all());
        $this->assertEquals([10500, 3500], $transactions->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->assertSame(['others', 'others'], $transactions->pluck('payee')->all());
        $this->assertSame('2026-11-10', substr((string) $transactions->first()->transaction_date, 0, 10));

        // Saving the date again raises nothing new.
        $this->actingAs($this->fundingManager())
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $m2->id,
                'zone_m1_approval_date' => '2026-11-12',
            ])
            ->assertOk();

        $this->assertSame(2, AccountTransaction::where('project_id', $project->id)->count());
    }

    public function test_the_approval_date_can_only_be_filed_from_the_zone_the_project_is_in(): void
    {
        $option = $this->financeOption([]);
        $project = $this->project($option);
        app(ZoneService::class)->move($project, $this->zone('m1')->id);

        $this->actingAs($this->fundingManager())
            ->postJson(route('zones.fields'), [
                'project_id' => $project->id,
                'zone_id' => $this->zone('m2')->id,
                'zone_m2_approval_date' => '2026-11-10',
            ])
            ->assertStatus(422);

        $this->assertNull(app(ZoneService::class)->approvalDate($project, $this->zone('m2')));
    }

    public function test_remaining_ignores_milestones_paid_on_another_base(): void
    {
        $m1 = $this->zone('m1');
        $option = $this->financeOption([
            ['label' => 'Deal Review', 'trigger_type' => 'project_created', 'amount_type' => 'fixed', 'amount_value' => 1000, 'amount_base' => 'customer_portion'],
            ['label' => 'Solar Milestone 1', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m1->id, 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others'],
            ['label' => 'Inspection Approval Date', 'trigger_type' => 'project_date', 'trigger_field' => 'inspection_approval_date', 'amount_type' => 'remaining', 'amount_value' => null, 'amount_base' => 'customer_portion'],
        ]);
        $project = $this->project($option);
        $service = app(FinanceMilestoneService::class);

        $service->triggerProjectCreated($project);
        app(ZoneService::class)->setApprovalDate($project, $m1, '2026-11-10');

        $project->forceFill(['inspection_approval_date' => '2026-11-20'])->save();
        $service->triggerDateMilestones($project->refresh(), ['inspection_approval_date']);

        $this->assertEquals(
            ['Deal Review' => 1000, 'Solar Milestone 1' => 10500, 'Inspection Approval Date' => 39000],
            AccountTransaction::where('project_id', $project->id)->pluck('amount', 'milestone')->map(fn ($a) => (float) $a)->all(),
            'The customer pays the rest of the customer portion; the TPO credit comes off nothing.'
        );
    }

    public function test_a_moved_into_zone_milestone_fires_once_and_the_backfill_never_fires_it(): void
    {
        $m2 = $this->zone('m2');
        $option = $this->financeOption([
            ['label' => 'Reached M2', 'trigger_type' => 'zone_entered', 'trigger_zone_id' => $m2->id, 'amount_type' => 'fixed', 'amount_value' => 250, 'amount_base' => 'contract_amount'],
        ]);

        $placed = $this->project($option);
        app(ZoneService::class)->backfill($placed, $m2);
        $this->assertSame(0, AccountTransaction::where('project_id', $placed->id)->count());

        $project = $this->project($option);
        $zones = app(ZoneService::class);
        $zones->move($project, $m2->id);
        $zones->move($project->refresh(), $this->zone('m1')->id);
        $zones->move($project->refresh(), $m2->id);

        $this->assertSame(1, AccountTransaction::where('project_id', $project->id)->count());
        $this->assertEquals(250, AccountTransaction::where('project_id', $project->id)->value('amount'));
    }

    public function test_a_tpo_milestone_on_a_customer_with_no_split_credit_raises_nothing(): void
    {
        $m1 = $this->zone('m1');
        $option = $this->financeOption([
            ['label' => 'Solar Milestone 1', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m1->id, 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others'],
        ]);
        $project = $this->project($option);
        $project->customer->finances->update(['solar_tpo_credit' => 0, 'tpo_split' => false]);

        app(ZoneService::class)->setApprovalDate($project->refresh(), $m1, '2026-11-10');

        $this->assertSame(0, AccountTransaction::where('project_id', $project->id)->count());
        $this->assertSame(0, ProjectFinanceMilestoneEvent::where('project_id', $project->id)->count());
    }

    /** The three M1 TPO rows a Prepaid PPA / Wheelhouse option carries. */
    private function m1TpoRows(): array
    {
        $m1 = $this->zone('m1');

        return [
            ['label' => 'Solar Milestone 1', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m1->id, 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others'],
            ['label' => 'Battery Milestone 1', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m1->id, 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'battery_tpo_credit', 'payee' => 'others'],
            ['label' => 'Third Party Credit Milestone 1', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m1->id, 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'single_third_party_credit', 'payee' => 'others'],
        ];
    }

    public function test_a_pre_split_customer_raises_only_the_third_party_credit_milestone(): void
    {
        $option = $this->financeOption($this->m1TpoRows());
        $project = $this->project($option);
        $project->customer->finances->update([
            'third_party_credit' => 20000,
            'solar_tpo_credit' => 0,
            'battery_tpo_credit' => 0,
            'tpo_split' => false,
        ]);

        app(ZoneService::class)->setApprovalDate($project->refresh(), $this->zone('m1'), '2026-11-10');

        $this->assertEquals(
            ['Third Party Credit Milestone 1' => 14000],
            AccountTransaction::where('project_id', $project->id)->pluck('amount', 'milestone')->map(fn ($a) => (float) $a)->all()
        );
        $this->assertSame('others', AccountTransaction::where('project_id', $project->id)->value('payee'));
        $this->assertSame(
            ['single_third_party_credit'],
            ProjectFinanceMilestoneEvent::where('project_id', $project->id)->pluck('amount_base')->all()
        );
    }

    public function test_a_split_customer_never_raises_the_third_party_credit_milestone(): void
    {
        // third_party_credit holds Solar + Battery (20,000) on a split customer;
        // reading it would pay the credit a second time.
        $option = $this->financeOption($this->m1TpoRows());
        $project = $this->project($option);

        app(ZoneService::class)->setApprovalDate($project, $this->zone('m1'), '2026-11-10');

        $this->assertEquals(
            ['Solar Milestone 1' => 10500, 'Battery Milestone 1' => 3500],
            AccountTransaction::where('project_id', $project->id)->pluck('amount', 'milestone')->map(fn ($a) => (float) $a)->all()
        );
    }

    public function test_a_pre_split_customer_never_raises_a_solar_or_battery_milestone(): void
    {
        // Even with a stray figure in the split columns, a customer saved
        // before the split is paid on its single credit only.
        $option = $this->financeOption($this->m1TpoRows());
        $project = $this->project($option);
        $project->customer->finances->update([
            'third_party_credit' => 20000,
            'solar_tpo_credit' => 15000,
            'battery_tpo_credit' => 5000,
            'tpo_split' => false,
        ]);

        app(ZoneService::class)->setApprovalDate($project->refresh(), $this->zone('m1'), '2026-11-10');

        $this->assertSame(
            ['Third Party Credit Milestone 1'],
            AccountTransaction::where('project_id', $project->id)->pluck('milestone')->all()
        );
    }

    public function test_a_customer_with_no_credit_raises_no_tpo_milestone(): void
    {
        $option = $this->financeOption($this->m1TpoRows());
        $project = $this->project($option);
        $project->customer->finances->update([
            'third_party_credit' => 0,
            'solar_tpo_credit' => 0,
            'battery_tpo_credit' => 0,
            'tpo_split' => false,
        ]);

        app(ZoneService::class)->setApprovalDate($project->refresh(), $this->zone('m1'), '2026-11-10');

        $this->assertSame(0, AccountTransaction::where('project_id', $project->id)->count());
        $this->assertSame(0, ProjectFinanceMilestoneEvent::where('project_id', $project->id)->count());
    }

    public function test_the_editor_accepts_the_third_party_credit_base(): void
    {
        $this->actingAs($this->superAdmin())->post(route('finance.option.store'), $this->financeOptionPayload([
            $this->row('Solar Milestone 1', 'zone_date:'.$this->zone('m1')->id, 'percent', 70, 'solar_tpo_credit', 'others'),
            $this->row('Third Party Credit Milestone 1', 'zone_date:'.$this->zone('m1')->id, 'percent', 70, 'single_third_party_credit', 'others'),
        ]))->assertSessionHasNoErrors();

        $this->assertSame(
            'single_third_party_credit',
            FinanceOption::where('name', 'Dynamic Financing')->firstOrFail()
                ->milestones()->where('label', 'Third Party Credit Milestone 1')->value('amount_base')
        );
    }

    public function test_the_seed_adds_the_third_party_credit_row_to_the_split_options_once(): void
    {
        $wheelhouse = $this->financeOption([]);
        $prepaid = $this->financeOption([]);
        $prepaid->update(['name' => 'Prepaid PPA']);
        $other = $this->financeOption([]);
        $other->update(['name' => 'Some Loan']);

        $migration = require database_path('migrations/2026_11_12_000001_seed_single_third_party_credit_milestone.php');
        $migration->up();
        $migration->up();

        foreach ([$wheelhouse, $prepaid] as $option) {
            foreach (['third_party_credit_m1' => ['m1', 70], 'third_party_credit_m2' => ['m2', 30]] as $key => [$zone, $percent]) {
                $rows = $option->milestones()->where('key', $key)->get();
                $this->assertCount(1, $rows, $key);
                $this->assertSame('single_third_party_credit', $rows->first()->amount_base);
                $this->assertSame('zone_date', $rows->first()->trigger_type);
                $this->assertSame($this->zone($zone)->id, (int) $rows->first()->trigger_zone_id);
                $this->assertEquals($percent, $rows->first()->amount_value);
                $this->assertSame('others', $rows->first()->payee);
            }
        }

        $this->assertSame(0, $other->milestones()->count());
    }

    public function test_m1_and_m2_each_raise_their_own_tpo_set_for_old_and_new_customers(): void
    {
        $m1 = $this->zone('m1');
        $m2 = $this->zone('m2');
        $option = $this->financeOption(array_merge($this->m1TpoRows(), [
            ['label' => 'Solar Milestone 2', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m2->id, 'amount_type' => 'percent', 'amount_value' => 30, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others'],
            ['label' => 'Battery Milestone 2', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m2->id, 'amount_type' => 'percent', 'amount_value' => 30, 'amount_base' => 'battery_tpo_credit', 'payee' => 'others'],
            ['label' => 'Third Party Credit Milestone 2', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m2->id, 'amount_type' => 'percent', 'amount_value' => 30, 'amount_base' => 'single_third_party_credit', 'payee' => 'others'],
        ]));
        $zones = app(ZoneService::class);
        $amounts = fn (Project $project) => AccountTransaction::where('project_id', $project->id)
            ->pluck('amount', 'milestone')->map(fn ($a) => (float) $a)->all();

        $old = $this->project($option);
        $old->customer->finances->update(['solar_tpo_credit' => 0, 'battery_tpo_credit' => 0, 'tpo_split' => false]);
        $zones->setApprovalDate($old->refresh(), $m1, '2026-11-10');
        $zones->setApprovalDate($old->refresh(), $m2, '2026-12-10');

        $this->assertEquals(
            ['Third Party Credit Milestone 1' => 14000, 'Third Party Credit Milestone 2' => 6000],
            $amounts($old),
            'A pre-split customer is paid its whole single credit, 70 + 30, and nothing on Solar / Battery.'
        );

        $new = $this->project($option);
        $zones->setApprovalDate($new, $m1, '2026-11-10');
        $zones->setApprovalDate($new->refresh(), $m2, '2026-12-10');

        $this->assertEquals(
            ['Solar Milestone 1' => 10500, 'Battery Milestone 1' => 3500, 'Solar Milestone 2' => 4500, 'Battery Milestone 2' => 1500],
            $amounts($new),
            'A split customer is paid on Solar / Battery only, and never on the single credit.'
        );
    }

    public function test_an_edited_amount_is_what_fires(): void
    {
        $option = $this->financeOption([
            ['label' => 'Permit Approval Date', 'trigger_type' => 'project_date', 'trigger_field' => 'permitting_approval_date', 'amount_type' => 'percent', 'amount_value' => 50, 'amount_base' => 'contract_amount'],
        ]);
        $option->milestones()->update(['amount_value' => 10]);
        $project = $this->project($option);

        $project->forceFill(['permitting_approval_date' => '2026-11-01'])->save();
        app(FinanceMilestoneService::class)->triggerDateMilestones($project->refresh(), ['permitting_approval_date']);

        $this->assertEquals(6000, AccountTransaction::where('project_id', $project->id)->value('amount'));
    }

    public function test_the_trigger_list_follows_the_zones_table(): void
    {
        Zone::create(['slug' => 'm3', 'name' => 'M3', 'order' => 6, 'show_in_list' => true, 'has_approval_date' => true]);

        $options = app(FinanceMilestoneService::class)->triggerOptions();
        $m3 = $this->zone('m3');

        $this->assertSame('M3 Approval Date', $options['Zone Dates']['zone_date:'.$m3->id]);
        $this->assertSame('Moved into M3', $options['Zone Moves']['zone_entered:'.$m3->id]);
        $this->assertArrayNotHasKey('zone_date:'.$this->zone('ntp')->id, $options['Zone Dates']);
        $this->assertArrayNotHasKey('zone_entered:'.$this->zone('archived')->id, $options['Zone Moves']);
    }

    public function test_an_option_seeded_with_only_tpo_rows_gets_the_standard_four_ahead_of_them(): void
    {
        $m1 = $this->zone('m1');
        $tpoOnly = $this->financeOption([]);
        $tpoOnly->update(['name' => 'Prepaid PPA']);
        $tpoOnly->milestones()->create(['key' => 'solar_tpo_m1', 'label' => 'Solar Milestone 1', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m1->id, 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others', 'sort_order' => 1]);

        $complete = FinanceOption::create(['name' => 'Complete', 'loan_id' => 0, 'holdback' => 0, 'dollar_watt_value' => 0, 'pto_restriction' => 0, 'no_of_days' => 0]);
        $complete->milestones()->create(['key' => 'deal_review', 'label' => 'Deal Review', 'trigger_type' => 'project_created', 'amount_type' => 'fixed', 'amount_value' => 1000, 'sort_order' => 1]);
        $complete->milestones()->create(['key' => 'solar_tpo_m1', 'label' => 'Solar Milestone 1', 'trigger_type' => 'zone_date', 'trigger_zone_id' => $m1->id, 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others', 'sort_order' => 2]);

        (require database_path('migrations/2026_11_03_000007_seed_default_milestones_beside_tpo_rows.php'))->up();

        $this->assertSame(
            ['deal_review', 'permit_approval', 'solar_install', 'inspection_approval', 'solar_tpo_m1'],
            $tpoOnly->milestones()->pluck('key')->all()
        );
        $this->assertSame('customer_portion', $tpoOnly->milestones()->where('key', 'inspection_approval')->value('amount_base'));
        $this->assertSame(['deal_review', 'solar_tpo_m1'], $complete->milestones()->pluck('key')->all());
    }

    public function test_the_m2_tab_shows_the_m1_approval_date(): void
    {
        $option = $this->financeOption([]);
        $project = $this->project($option);
        $m1 = $this->zone('m1');
        $m2 = $this->zone('m2');
        app(ZoneService::class)->move($project, $m2->id);
        app(ZoneService::class)->setApprovalDate($project, $m1, '2026-11-10');

        Role::firstOrCreate(['name' => 'Service Manager']);
        $user = $this->fundingManager();
        $user->roles->first()->givePermissionTo(Permission::firstOrCreate(['name' => 'View Project']));

        $this->actingAs($user)
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertSee('M1 Approval Date')
            ->assertSee('id="zone-field-'.$m2->id.'-zone_m1_approval_date"', false)
            ->assertDontSee('id="zone-field-'.$m1->id.'-zone_m1_approval_date"', false)
            ->assertSee('value="2026-11-10"', false);
    }

    public function test_a_payee_added_from_the_editor_can_be_picked_and_is_what_fires(): void
    {
        $admin = $this->superAdmin();

        $this->assertSame(
            ['sales_partner', 'sub_contractor', 'supplier', 'customer', 'others'],
            array_keys(AccountTransaction::payeeOptions()),
            'The five built-in payees stay, under their old keys.'
        );

        $response = $this->actingAs($admin)
            ->postJson(route('finance.milestone.payee.store'), ['label' => '  Solar   Fund LLC '])
            ->assertOk()
            ->assertJson(['key' => 'solar_fund_llc', 'label' => 'Solar Fund LLC', 'created' => true]);

        // Same name again (any case) is the same payee, not a second one.
        $this->actingAs($admin)
            ->postJson(route('finance.milestone.payee.store'), ['label' => 'solar fund llc'])
            ->assertJson(['key' => 'solar_fund_llc', 'created' => false]);
        $this->assertSame(1, Payee::where('label', 'Solar Fund LLC')->count());

        $this->actingAs($admin)
            ->postJson(route('finance.milestone.payee.store'), ['label' => '!!!'])
            ->assertStatus(422);

        $this->assertSame('Solar Fund LLC', AccountTransaction::payeeOptions()[$response->json('key')]);

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            $this->row('Deal Review', 'project_created', 'fixed', 1000, 'contract_amount', 'solar_fund_llc'),
        ]))->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('finance.option.store'), ['name' => 'Bad Payee'] + $this->financeOptionPayload([
            $this->row('Deal Review', 'project_created', 'fixed', 1000, 'contract_amount', 'nobody'),
        ]))->assertSessionHasErrors('milestones.0.payee');

        $option = FinanceOption::where('name', 'Dynamic Financing')->firstOrFail();
        app(FinanceMilestoneService::class)->triggerProjectCreated($this->project($option));

        $transaction = AccountTransaction::where('milestone', 'Deal Review')->firstOrFail();
        $this->assertSame('solar_fund_llc', $transaction->payee);
        $this->assertSame('Solar Fund LLC', $transaction->payee_label);
    }

    public function test_the_editor_offers_added_payees_and_the_add_option(): void
    {
        $admin = $this->superAdmin();
        Payee::findOrCreateByLabel('Solar Fund LLC');

        $this->actingAs($admin)
            ->get(route('finance.option.types'))
            ->assertOk()
            ->assertSee('<option value="solar_fund_llc"', false)
            ->assertSee('<option value="__new__">+ Add new payee', false)
            ->assertSee('id="milestone_payee_modal"', false);
    }

    /**
     * Solar + Battery Milestone 1 on Project Create, and Commission 1 / 2 that
     * wait for them: half the commission once both M1 rows are closed, the
     * rest once both M2 rows are.
     */
    private function commissionOption(): FinanceOption
    {
        return $this->financeOption([
            ['label' => 'Solar Milestone 1', 'trigger_type' => 'project_created', 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others'],
            ['label' => 'Battery Milestone 1', 'trigger_type' => 'project_created', 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'battery_tpo_credit', 'payee' => 'others'],
            ['label' => 'Commission 1', 'trigger_type' => 'milestone_closed', 'trigger_milestone_keys' => ['m_0', 'm_1'], 'amount_type' => 'percent', 'amount_value' => 50, 'amount_base' => 'commission', 'payee' => 'sales_partner', 'direction' => 'out'],
            ['label' => 'Solar Milestone 2', 'trigger_type' => 'project_created', 'amount_type' => 'percent', 'amount_value' => 30, 'amount_base' => 'solar_tpo_credit', 'payee' => 'others'],
            ['label' => 'Battery Milestone 2', 'trigger_type' => 'project_created', 'amount_type' => 'percent', 'amount_value' => 30, 'amount_base' => 'battery_tpo_credit', 'payee' => 'others'],
            ['label' => 'Commission 2', 'trigger_type' => 'milestone_closed', 'trigger_milestone_keys' => ['m_3', 'm_4'], 'amount_type' => 'remaining', 'amount_value' => null, 'amount_base' => 'commission', 'payee' => 'sales_partner', 'direction' => 'out'],
        ]);
    }

    private function close(Project $project, string $milestone, string $date): void
    {
        AccountTransaction::where('project_id', $project->id)->where('milestone', $milestone)->firstOrFail()
            ->update(['status' => AccountTransaction::STATUS_CLOSED, 'settled_amount' => 1, 'settled_date' => $date]);
    }

    private function transaction(Project $project, string $milestone): ?AccountTransaction
    {
        return AccountTransaction::where('project_id', $project->id)->where('milestone', $milestone)->first();
    }

    public function test_a_commission_fires_when_the_last_of_its_milestones_closes(): void
    {
        $project = $this->project($this->commissionOption());
        app(FinanceMilestoneService::class)->triggerProjectCreated($project);

        $this->assertNull($this->transaction($project, 'Commission 1'), 'Nothing is closed yet.');

        $this->close($project, 'Battery Milestone 1', '2026-12-01');
        $this->assertNull($this->transaction($project, 'Commission 1'), 'Solar Milestone 1 is still open.');

        $this->close($project, 'Solar Milestone 1', '2026-12-03');
        $commission = $this->transaction($project, 'Commission 1');
        $this->assertNotNull($commission, 'Both are closed: Commission 1 fires on the last one.');
        $this->assertEquals(-1000, (float) $commission->amount, '50% of the customer\'s 2,000 commission, paid out.');
        $this->assertSame('sales_partner', $commission->payee);
        $this->assertSame('2026-12-03', \Carbon\Carbon::parse($commission->transaction_date)->toDateString(), 'Dated the day the last one was settled.');
        $this->assertSame('2026-12-11', \Carbon\Carbon::parse($commission->due_date)->toDateString(), 'Due on the pay run after: the Friday of the next week.');
        $this->assertNull($this->transaction($project, 'Commission 2'), 'Commission 2 waits for the M2 rows.');

        $this->close($project, 'Solar Milestone 2', '2026-12-10');
        $this->close($project, 'Battery Milestone 2', '2026-12-12');
        $this->assertEquals(-1000, (float) $this->transaction($project, 'Commission 2')->amount, 'Remaining of the commission.');

        // Reopened and closed again: never a second one.
        $this->transaction($project, 'Solar Milestone 1')->update(['status' => AccountTransaction::STATUS_OPEN]);
        $this->close($project, 'Solar Milestone 1', '2026-12-15');
        $this->assertSame(1, AccountTransaction::where('project_id', $project->id)->where('milestone', 'Commission 1')->count());
    }

    public function test_a_watched_milestone_that_raises_nothing_is_not_waited_for(): void
    {
        $project = $this->project($this->commissionOption());
        $project->customer->finances->update(['battery_tpo_credit' => 0, 'third_party_credit' => 15000, 'customer_portion' => 45000]);
        app(FinanceMilestoneService::class)->triggerProjectCreated($project->refresh());

        $this->assertNull($this->transaction($project, 'Battery Milestone 1'), 'No battery credit: nothing to raise.');

        $this->close($project, 'Solar Milestone 1', '2026-12-03');

        $this->assertEquals(-1000, (float) $this->transaction($project, 'Commission 1')?->amount, 'Fires on Solar alone.');
    }

    public function test_a_watched_milestone_that_can_still_fire_is_waited_for(): void
    {
        $option = $this->financeOption([
            ['label' => 'Solar Milestone 1', 'trigger_type' => 'project_created', 'amount_type' => 'percent', 'amount_value' => 70, 'amount_base' => 'solar_tpo_credit'],
            ['label' => 'Inspection', 'trigger_type' => 'project_date', 'trigger_field' => 'inspection_approval_date', 'amount_type' => 'fixed', 'amount_value' => 500],
            ['label' => 'Commission 1', 'trigger_type' => 'milestone_closed', 'trigger_milestone_keys' => ['m_0', 'm_1'], 'amount_type' => 'fixed', 'amount_value' => 300, 'amount_base' => 'commission'],
        ]);
        $project = $this->project($option);
        $service = app(FinanceMilestoneService::class);
        $service->triggerProjectCreated($project);

        $this->close($project, 'Solar Milestone 1', '2026-12-03');
        $this->assertNull($this->transaction($project, 'Commission 1'), 'Inspection has not fired yet, but it will.');

        $project->forceFill(['inspection_approval_date' => '2026-12-08'])->save();
        $service->triggerDateMilestones($project->refresh(), ['inspection_approval_date']);
        $this->close($project, 'Inspection', '2026-12-09');

        $this->assertEquals(300, (float) $this->transaction($project, 'Commission 1')?->amount);
    }

    public function test_the_editor_saves_a_row_waiting_on_rows_created_in_the_same_save(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            ['ref' => 'new_a'] + $this->row('Solar Milestone 1', 'project_created', 'percent', 70, 'solar_tpo_credit'),
            ['ref' => 'new_b'] + $this->row('Battery Milestone 1', 'project_created', 'percent', 70, 'battery_tpo_credit'),
            ['ref' => 'new_c', 'watch' => 'new_a,new_b'] + $this->row('Commission 1', 'milestone_closed', 'percent', 50, 'commission', 'sales_partner'),
        ]))->assertSessionHasNoErrors();

        $rows = FinanceOption::where('name', 'Dynamic Financing')->firstOrFail()->milestones()->get()->keyBy('label');
        $commission = $rows['Commission 1'];

        $this->assertSame('milestone_closed', $commission->trigger_type);
        $this->assertSame('commission', $commission->amount_base);
        $this->assertSame([$rows['Solar Milestone 1']->key, $rows['Battery Milestone 1']->key], $commission->trigger_milestone_keys);

        // Re-saved from the editor (refs are now keys), the link holds.
        $this->actingAs($admin)->post(route('finance.option.update'), ['id' => $commission->finance_option_id] + $this->financeOptionPayload(
            $rows->values()->map(fn ($row) => app(FinanceMilestoneService::class)->formRow($row))->all()
        ))->assertSessionHasNoErrors();

        $this->assertSame([$rows['Solar Milestone 1']->key, $rows['Battery Milestone 1']->key], $commission->refresh()->trigger_milestone_keys);
    }

    public function test_the_editor_refuses_a_row_that_waits_on_nothing_itself_or_a_circle(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            ['ref' => 'a', 'watch' => ''] + $this->row('A', 'milestone_closed', 'fixed', 10),
        ]))->assertSessionHasErrors('milestones.0.watch');

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            ['ref' => 'a', 'watch' => 'a'] + $this->row('A', 'milestone_closed', 'fixed', 10),
        ]))->assertSessionHasErrors('milestones.0.watch');

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            ['ref' => 'a', 'watch' => 'b'] + $this->row('A', 'milestone_closed', 'fixed', 10),
            ['ref' => 'b', 'watch' => 'a'] + $this->row('B', 'milestone_closed', 'fixed', 10),
        ]))->assertSessionHasErrors('milestones.0.watch');

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            ['ref' => 'a', 'watch' => 'gone'] + $this->row('A', 'milestone_closed', 'fixed', 10),
        ]))->assertSessionHasErrors('milestones.0.watch');
    }

    public function test_the_editor_offers_the_commission_base_and_the_milestone_closed_trigger(): void
    {
        $this->actingAs($this->superAdmin())
            ->get(route('finance.option.types'))
            ->assertOk()
            ->assertSee('<option value="commission"', false)
            ->assertSee('<option value="milestone_closed"', false);
    }

    private function emailRecipient(): void
    {
        \App\Models\FinanceMilestoneEmailRecipient::create(['email' => 'accounts@example.test', 'mode' => FinanceMilestoneService::MODE_TEST, 'is_active' => true]);
    }

    private function mailedFor(string $milestone): int
    {
        return Queue::pushed(\App\Jobs\SendHtmlEmailJob::class, fn ($job) => str_ends_with($job->subject, ' - '.$milestone))->count();
    }

    public function test_a_milestone_raised_on_project_create_emails_only_when_its_email_trigger_happens(): void
    {
        $this->emailRecipient();
        $option = $this->financeOption([
            ['label' => 'Deal Review', 'trigger_type' => 'project_created', 'amount_type' => 'fixed', 'amount_value' => 1000],
            ['label' => 'Permit Approval Date', 'trigger_type' => 'project_created', 'email_trigger' => 'project_date:permitting_approval_date', 'amount_type' => 'percent', 'amount_value' => 50],
        ]);
        $project = $this->project($option);
        $service = app(FinanceMilestoneService::class);

        $service->triggerProjectCreated($project);

        $this->assertNotNull($this->transaction($project, 'Permit Approval Date'), 'The transaction is raised on Project Create.');
        $this->assertSame(1, $this->mailedFor('Deal Review'), 'No email trigger: mailed with the transaction.');
        $this->assertSame(0, $this->mailedFor('Permit Approval Date'), 'Waits for the Permit Approval Date.');

        // Another date saved: still waiting.
        $project->forceFill(['solar_install_date' => '2026-12-01'])->save();
        $service->triggerDateMilestones($project->refresh(), ['solar_install_date']);
        $this->assertSame(0, $this->mailedFor('Permit Approval Date'));

        // The field posted empty is not "entered".
        $service->triggerDateMilestones($project, ['permitting_approval_date']);
        $this->assertSame(0, $this->mailedFor('Permit Approval Date'));

        $project->forceFill(['permitting_approval_date' => '2026-12-05'])->save();
        $service->triggerDateMilestones($project->refresh(), ['permitting_approval_date']);
        $this->assertSame(1, $this->mailedFor('Permit Approval Date'), 'Entered: the email goes.');

        $job = Queue::pushed(\App\Jobs\SendHtmlEmailJob::class, fn ($job) => str_ends_with($job->subject, ' - Permit Approval Date'))->first();
        $this->assertSame('accounts@example.test', $job->to);
        $this->assertStringContainsString('30,000.00', $job->body, '50% of the 60,000 contract.');

        // Saved again: never twice.
        $service->triggerDateMilestones($project, ['permitting_approval_date']);
        $this->assertSame(1, $this->mailedFor('Permit Approval Date'));
        $this->assertNotNull(ProjectFinanceMilestoneEvent::where('project_id', $project->id)->where('key', 'm_1')->value('email_sent_at'));
    }

    public function test_an_email_trigger_that_already_happened_sends_with_the_transaction(): void
    {
        $this->emailRecipient();
        $m1 = $this->zone('m1');
        $option = $this->financeOption([
            ['label' => 'Install Payment', 'trigger_type' => 'project_date', 'trigger_field' => 'inspection_approval_date', 'email_trigger' => 'project_date:permitting_approval_date', 'amount_type' => 'fixed', 'amount_value' => 500],
            ['label' => 'M1 Payment', 'trigger_type' => 'project_created', 'email_trigger' => 'zone_date:'.$m1->id, 'amount_type' => 'fixed', 'amount_value' => 700],
        ]);
        $project = $this->project($option);
        $service = app(FinanceMilestoneService::class);
        $project->forceFill(['permitting_approval_date' => '2026-12-01', 'inspection_approval_date' => '2026-12-04'])->save();

        $service->triggerProjectCreated($project->refresh());

        $this->assertSame(1, $this->mailedFor('Install Payment'), 'The permit date was already in.');
        $this->assertSame(0, $this->mailedFor('M1 Payment'));

        app(ZoneService::class)->setApprovalDate($project, $m1, '2026-12-06');

        $this->assertSame(1, $this->mailedFor('M1 Payment'), 'A zone date works as an email trigger too.');
    }

    public function test_the_editor_saves_an_email_trigger_and_refuses_an_unknown_one(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            ['email_trigger' => 'project_date:password'] + $this->row('A', 'project_created', 'fixed', 10),
        ]))->assertSessionHasErrors('milestones.0.email_trigger');

        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            ['email_trigger' => ''] + $this->row('Deal Review', 'project_created', 'fixed', 1000),
            ['email_trigger' => 'project_date:permitting_approval_date'] + $this->row('Permit', 'project_created', 'percent', 50),
        ]))->assertSessionHasNoErrors();

        $rows = FinanceOption::where('name', 'Dynamic Financing')->firstOrFail()->milestones()->pluck('email_trigger', 'label');
        $this->assertNull($rows['Deal Review']);
        $this->assertSame('project_date:permitting_approval_date', $rows['Permit']);

        $this->actingAs($admin)->get(route('finance.option.types'))
            ->assertOk()
            ->assertSee('Email Trigger')
            ->assertSee('<option value="project_date:hoa_approval_date"', false);
    }

    public function test_no_email_raises_the_transaction_and_never_mails_it(): void
    {
        $this->emailRecipient();
        $option = $this->financeOption([
            ['label' => 'Quiet Payment', 'trigger_type' => 'project_created', 'email_trigger' => 'none', 'amount_type' => 'fixed', 'amount_value' => 400],
        ]);
        $project = $this->project($option);
        $service = app(FinanceMilestoneService::class);

        $service->triggerProjectCreated($project);
        $project->forceFill(['permitting_approval_date' => '2026-12-05'])->save();
        $service->triggerDateMilestones($project->refresh(), array_keys(config('finance_milestones.email_project_dates')));

        $this->assertEquals(400, (float) $this->transaction($project, 'Quiet Payment')?->amount);
        $this->assertSame(0, $this->mailedFor('Quiet Payment'));

        $this->actingAs($this->superAdmin())->post(route('finance.option.store'), $this->financeOptionPayload([
            ['email_trigger' => 'none'] + $this->row('Silent', 'project_created', 'fixed', 10),
        ]))->assertSessionHasNoErrors();
        $this->assertSame('none', FinanceOptionMilestone::where('label', 'Silent')->value('email_trigger'));
    }

    /** Expected AR rows the portal shows a finance user, keyed by item id. */
    private function expectedAr(): \Illuminate\Support\Collection
    {
        UserType::firstOrCreate(['name' => 'Admin']);
        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Finance Lead']);
        foreach ([\App\Services\TransactionPortalService::PERMISSION_PAGE, \App\Services\TransactionPortalService::PERMISSION_EXPECTED, \App\Services\TransactionPortalService::PERMISSION_OTHER] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission]));
        }
        $user->assignRole($role);

        return collect(app(\App\Services\TransactionPortalService::class)->rows($user, now()->subYear(), now()->addYear()))
            ->where('b', 'ear')
            ->keyBy('milestone');
    }

    public function test_a_milestone_waits_out_of_expected_ar_until_its_email_trigger_and_is_due_on_its_date(): void
    {
        $this->emailRecipient();
        $option = $this->financeOption([
            ['label' => 'Deal Review', 'trigger_type' => 'project_created', 'amount_type' => 'fixed', 'amount_value' => 1000],
            ['label' => 'Permit Approval Date', 'trigger_type' => 'project_created', 'email_trigger' => 'project_date:permitting_approval_date', 'amount_type' => 'percent', 'amount_value' => 50],
            ['label' => 'Quiet', 'trigger_type' => 'project_created', 'email_trigger' => 'none', 'amount_type' => 'fixed', 'amount_value' => 300],
        ]);
        $project = $this->project($option);
        $service = app(FinanceMilestoneService::class);
        $service->triggerProjectCreated($project);

        $permit = $this->transaction($project, 'Permit Approval Date');
        $this->assertTrue($permit->awaiting_email_trigger);
        $this->assertSame('Permit Approval Date', $permit->email_trigger_label, 'Kept up front, so the project page can say what it waits for.');
        $this->assertNull($permit->due_date);

        $ear = $this->expectedAr();
        $this->assertFalse($ear->has('Permit Approval Date'), 'Raised on Project Create, but not expected yet.');
        $this->assertTrue($ear->has('Deal Review'));
        $this->assertTrue($ear->has('Quiet'), 'No email: nothing to wait for.');

        $dealReview = $this->transaction($project, 'Deal Review');
        $this->assertSame('With the transaction', $dealReview->email_trigger_label);
        $this->assertSame(now()->toDateString(), \Carbon\Carbon::parse($dealReview->due_date)->toDateString());
        $this->assertNotNull($dealReview->email_sent_at);
        $quiet = $this->transaction($project, 'Quiet');
        $this->assertSame('No email', $quiet->email_trigger_label);
        $this->assertNull($quiet->email_sent_at);

        // Entered a few days later, back-dated: due on the permit's own date.
        $project->forceFill(['permitting_approval_date' => '2026-11-28'])->save();
        $service->triggerDateMilestones($project->refresh(), ['permitting_approval_date']);

        $permit->refresh();
        $this->assertFalse($permit->awaiting_email_trigger);
        $this->assertSame('2026-11-28', \Carbon\Carbon::parse($permit->due_date)->toDateString());
        $this->assertSame('2026-11-28', \Carbon\Carbon::parse($permit->email_trigger_date)->toDateString());
        $this->assertNotNull($permit->email_sent_at);
        $this->assertSame('2026-11-28', ProjectFinanceMilestoneEvent::where('account_transaction_id', $permit->id)->value('email_trigger_date'));

        $row = $this->expectedAr()['Permit Approval Date'];
        $this->assertSame('2026-11-28', $row['expected'], 'Expected Receivable Date = the trigger date.');
        $this->assertSame('Permit Approval Date', $row['emailTrigger']);
        $this->assertSame(now()->toDateString(), $row['emailSent']);
    }

    public function test_a_milestone_paid_before_its_email_trigger_is_recorded_but_not_mailed(): void
    {
        $this->emailRecipient();
        $option = $this->financeOption([
            ['label' => 'Permit Approval Date', 'trigger_type' => 'project_created', 'email_trigger' => 'project_date:permitting_approval_date', 'amount_type' => 'fixed', 'amount_value' => 500],
        ]);
        $project = $this->project($option);
        $service = app(FinanceMilestoneService::class);
        $service->triggerProjectCreated($project);

        $this->close($project, 'Permit Approval Date', '2026-11-20');
        $project->forceFill(['permitting_approval_date' => '2026-11-28'])->save();
        $service->triggerDateMilestones($project->refresh(), ['permitting_approval_date']);

        $permit = $this->transaction($project, 'Permit Approval Date');
        $this->assertSame(0, $this->mailedFor('Permit Approval Date'), 'Already collected: no "please collect".');
        $this->assertFalse($permit->awaiting_email_trigger);
        $this->assertNull($permit->email_sent_at);
        $this->assertSame('2026-11-28', \Carbon\Carbon::parse($permit->email_trigger_date)->toDateString());
    }

    private function addInvoice(Project $project, string $type, string $date): \App\Models\ProjectInvoiceDetail
    {
        return \App\Models\ProjectInvoiceDetail::create([
            'project_id' => $project->id,
            'invoice_type' => $type,
            'invoice_date' => $date,
            'amount' => 2500,
            'file_name' => 'INVOICE_1_'.$type.'.pdf',
            'original_file_name' => 'INVOICE_1_'.$type.'.pdf',
            'file_path' => 'invoices/INVOICE_1_'.$type.'.pdf',
        ]);
    }

    public function test_a_material_milestone_is_released_by_the_first_material_invoice_on_its_invoice_date(): void
    {
        $this->emailRecipient();
        $option = $this->financeOption([
            ['label' => 'Material Milestone', 'trigger_type' => 'project_created', 'email_trigger' => 'invoice:material', 'amount_type' => 'fixed', 'amount_value' => 900],
        ]);
        $project = $this->project($option);
        app(FinanceMilestoneService::class)->triggerProjectCreated($project);

        $material = $this->transaction($project, 'Material Milestone');
        $this->assertTrue($material->awaiting_email_trigger);
        $this->assertSame('Material Invoice Date', $material->email_trigger_label);

        $this->addInvoice($project, 'labor', '2026-11-15');
        $this->assertTrue($material->refresh()->awaiting_email_trigger, 'A Labor invoice is not the Material one.');

        $this->addInvoice($project, 'material', '2026-11-20');

        $material->refresh();
        $this->assertFalse($material->awaiting_email_trigger);
        $this->assertSame('2026-11-20', \Carbon\Carbon::parse($material->due_date)->toDateString(), 'Due on the invoice date.');
        $this->assertSame('2026-11-20', \Carbon\Carbon::parse($material->email_trigger_date)->toDateString());
        $this->assertSame(1, $this->mailedFor('Material Milestone'));
        $this->assertTrue($this->expectedAr()->has('Material Milestone'));

        $this->addInvoice($project, 'material', '2026-11-25');
        $this->assertSame(1, $this->mailedFor('Material Milestone'), 'A second material invoice changes nothing.');
        $this->assertSame('2026-11-20', \Carbon\Carbon::parse($material->refresh()->due_date)->toDateString());
    }

    public function test_a_material_invoice_already_on_file_releases_the_milestone_when_it_is_raised(): void
    {
        $this->emailRecipient();
        $option = $this->financeOption([
            ['label' => 'Material Milestone', 'trigger_type' => 'project_date', 'trigger_field' => 'solar_install_date', 'email_trigger' => 'invoice:material', 'amount_type' => 'fixed', 'amount_value' => 900],
        ]);
        $project = $this->project($option);
        $this->addInvoice($project, 'material', '2026-11-18');

        $project->forceFill(['solar_install_date' => '2026-11-30'])->save();
        app(FinanceMilestoneService::class)->triggerDateMilestones($project->refresh(), ['solar_install_date']);

        $material = $this->transaction($project, 'Material Milestone');
        $this->assertFalse($material->awaiting_email_trigger);
        $this->assertSame('2026-11-18', \Carbon\Carbon::parse($material->due_date)->toDateString());
        $this->assertSame(1, $this->mailedFor('Material Milestone'));
    }

    public function test_a_payable_commission_lands_in_commission_payable_and_mails_please_pay(): void
    {
        $this->emailRecipient();
        $project = $this->project($this->commissionOption());
        app(FinanceMilestoneService::class)->triggerProjectCreated($project);
        $this->close($project, 'Solar Milestone 1', '2026-12-03');
        $this->close($project, 'Battery Milestone 1', '2026-12-04');

        $commission = $this->transaction($project, 'Commission 1');
        $this->assertEquals(-1000, (float) $commission->amount);
        $this->assertSame('com', app(\App\Services\TransactionPortalService::class)->sectionOf($commission), 'Commission Payable, not Expected AR.');
        $this->assertFalse($this->expectedAr()->has('Commission 1'));

        $job = Queue::pushed(\App\Jobs\SendHtmlEmailJob::class, fn ($job) => str_ends_with($job->subject, ' - Commission 1'))->first();
        $this->assertNotNull($job);
        $this->assertStringStartsWith('Finance Milestone Payable:', $job->subject);
        $this->assertStringContainsString('Please pay $1,000.00 to Milestone Partner', $job->body);
    }

    public function test_the_editor_saves_a_rows_direction(): void
    {
        $this->actingAs($this->superAdmin())->post(route('finance.option.store'), $this->financeOptionPayload([
            ['direction' => 'out'] + $this->row('Commission 1', 'project_created', 'percent', 50, 'commission', 'sales_partner'),
            $this->row('Deal Review', 'project_created', 'fixed', 1000),
        ]))->assertSessionHasNoErrors();

        $this->assertSame(
            ['Commission 1' => 'out', 'Deal Review' => 'in'],
            FinanceOptionMilestone::whereIn('label', ['Commission 1', 'Deal Review'])->pluck('direction', 'label')->all()
        );
    }

    /** A row added after the project passed its trigger: what went wrong in Dec 2026. */
    private function rowAddedLater(FinanceOption $option, string $emailTrigger = 'project_date:solar_install_date'): FinanceOptionMilestone
    {
        return $option->milestones()->create([
            'label' => 'Solar Install Date',
            'key' => 'solar_install_late',
            'trigger_type' => 'project_created',
            'email_trigger' => $emailTrigger,
            'amount_type' => 'percent',
            'amount_value' => 35,
            'amount_base' => 'customer_portion',
            'payee' => 'customer',
            'sort_order' => 9,
            'is_active' => true,
        ]);
    }

    public function test_the_catch_up_raises_a_row_an_existing_project_never_got_and_its_email_then_goes(): void
    {
        $this->emailRecipient();
        $option = $this->financeOption([
            ['label' => 'Deal Review', 'trigger_type' => 'project_created', 'amount_type' => 'fixed', 'amount_value' => 1000],
        ]);
        $project = $this->project($option);
        $service = app(FinanceMilestoneService::class);
        $service->triggerProjectCreated($project);
        $this->rowAddedLater($option);

        // The bug: the project never gets the new row, so its date sends nothing.
        $project->forceFill(['solar_install_date' => '2026-12-20'])->save();
        $service->triggerDateMilestones($project->refresh(), ['solar_install_date']);
        $this->assertNull($this->transaction($project, 'Solar Install Date'));
        $project->forceFill(['solar_install_date' => null])->save();

        $plan = app(\App\Services\FinanceMilestoneCatchUp::class)->plan($project->refresh());
        $this->assertSame([], $plan['reasons']);
        $this->assertSame(['Solar Install Date'], array_column($plan['rows'], 'label'));
        $this->assertSame('held', $plan['rows'][0]['email']);
        $this->assertEquals(14000, $plan['rows'][0]['amount'], '35% of the 40,000 customer portion.');

        app(\App\Services\FinanceMilestoneCatchUp::class)->run($plan);

        $transaction = $this->transaction($project, 'Solar Install Date');
        $this->assertNotNull($transaction);
        $this->assertTrue((bool) $transaction->awaiting_email_trigger, 'Held until its date, like any new project.');
        $this->assertSame(0, $this->mailedFor('Solar Install Date'));

        $project->forceFill(['solar_install_date' => '2026-12-20'])->save();
        $service->triggerDateMilestones($project->refresh(), ['solar_install_date']);
        $this->assertSame(1, $this->mailedFor('Solar Install Date'), 'Now the date sends its email.');

        $this->assertSame([], app(\App\Services\FinanceMilestoneCatchUp::class)->plan($project->refresh())['rows'], 'Never raised twice.');
    }

    public function test_the_catch_up_leaves_a_project_whose_money_is_already_recorded_under_another_name(): void
    {
        $option = $this->financeOption([
            ['label' => 'Deal Review', 'trigger_type' => 'project_created', 'amount_type' => 'fixed', 'amount_value' => 1000],
        ]);
        $project = $this->project($option);
        app(FinanceMilestoneService::class)->triggerProjectCreated($project);
        $this->rowAddedLater($option);
        // Entered by hand: the rest of the customer's money is already in.
        AccountTransaction::create(['project_id' => $project->id, 'payee' => 'customer', 'milestone' => 'Full Payment', 'amount' => 39000,
            'deduction_amount' => 0, 'transaction_date' => '2026-12-01', 'status' => AccountTransaction::STATUS_CLOSED]);

        $plan = app(\App\Services\FinanceMilestoneCatchUp::class)->plan($project->refresh());

        $this->assertNotSame([], $plan['reasons']);
        $this->assertStringContainsString('customer side', implode(' ', $plan['reasons']));
        $this->expectException(\RuntimeException::class);
        app(\App\Services\FinanceMilestoneCatchUp::class)->run($plan);
    }

    public function test_an_email_now_row_counts_only_when_its_date_was_entered_after_the_row_changed(): void
    {
        $this->emailRecipient();
        $option = $this->financeOption([
            ['label' => 'Deal Review', 'trigger_type' => 'project_created', 'amount_type' => 'fixed', 'amount_value' => 1000],
        ]);
        $project = $this->project($option);
        app(FinanceMilestoneService::class)->triggerProjectCreated($project);
        $row = $this->rowAddedLater($option);
        \Illuminate\Support\Facades\DB::table('finance_option_milestones')->where('id', $row->id)->update(['updated_at' => '2026-12-05 10:00:00']);
        $project->forceFill(['solar_install_date' => '2026-12-14'])->save();
        $log = fn (string $at) => \Illuminate\Support\Facades\DB::table('activity_log')->insert([
            'log_name' => 'default', 'description' => 'updated the project fields', 'subject_type' => Project::class, 'subject_id' => $project->id,
            'properties' => json_encode(['solar_install_date' => '2026-12-14']), 'created_at' => $at, 'updated_at' => $at,
        ]);
        $catchUp = app(\App\Services\FinanceMilestoneCatchUp::class);

        $log('2026-12-01 09:00:00');
        $plan = $catchUp->plan($project->refresh());
        $this->assertSame('now', $plan['rows'][0]['email']);
        $this->assertStringContainsString('before the row changed', implode(' ', $plan['reasons']), 'Entered under the old setup: a person decides.');

        \Illuminate\Support\Facades\DB::table('activity_log')->where('subject_id', $project->id)->delete();
        $log('2026-12-07 15:56:01');
        $plan = $catchUp->plan($project->refresh());
        $this->assertSame([], $plan['reasons']);
        $this->assertSame(1, $plan['emails_now']);

        $this->artisan('finance-milestones:catch-up', ['--run' => true])->assertSuccessful();
        $this->assertNull($this->transaction($project, 'Solar Install Date'), 'It would email at once: not without --allow-emails.');

        $this->artisan('finance-milestones:catch-up', ['--run' => true, '--allow-emails' => true])->assertSuccessful();
        $this->assertNotNull($this->transaction($project, 'Solar Install Date'));
        $this->assertSame(1, $this->mailedFor('Solar Install Date'), 'The missed email goes now.');

        array_map('unlink', glob(storage_path('app/exports/finance-milestone-catch-up-*.json')) ?: []);
    }

    public function test_the_catch_up_command_writes_nothing_without_run(): void
    {
        $option = $this->financeOption([
            ['label' => 'Deal Review', 'trigger_type' => 'project_created', 'amount_type' => 'fixed', 'amount_value' => 1000],
        ]);
        $project = $this->project($option);
        app(FinanceMilestoneService::class)->triggerProjectCreated($project);
        $this->rowAddedLater($option);
        $before = AccountTransaction::count();

        $this->artisan('finance-milestones:catch-up')->expectsOutputToContain('Nothing written')->assertSuccessful();
        $this->assertSame($before, AccountTransaction::count());

        $this->artisan('finance-milestones:catch-up', ['--run' => true, '--option' => [$option->id]])->assertSuccessful();
        $this->assertSame($before + 1, AccountTransaction::count());

        $this->artisan('finance-milestones:catch-up', ['--run' => true])->assertSuccessful();
        $this->assertSame($before + 1, AccountTransaction::count(), 'Safe to run twice.');

        array_map('unlink', glob(storage_path('app/exports/finance-milestone-catch-up-*.json')) ?: []);
    }

    public function test_the_editor_warns_when_a_save_leaves_existing_projects_without_a_row(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin)->post(route('finance.option.store'), $this->financeOptionPayload([
            $this->row('Deal Review', 'project_created', 'fixed', 1000),
        ]))->assertSessionHasNoErrors();
        $option = FinanceOption::where('name', 'Dynamic Financing')->firstOrFail();
        $dealReview = $option->milestones()->first();
        $project = $this->project($option);
        app(FinanceMilestoneService::class)->triggerProjectCreated($project);

        // Saved unchanged: nothing to say.
        $this->actingAs($admin)->post(route('finance.option.update'), ['id' => $option->id] + $this->financeOptionPayload([
            $this->row('Deal Review', 'project_created', 'fixed', 1000, 'contract_amount', 'customer', $dealReview->id),
        ]))->assertSessionMissing('warning');

        // A new Project Create row: the existing project will never get it.
        $this->actingAs($admin)->post(route('finance.option.update'), ['id' => $option->id] + $this->financeOptionPayload([
            $this->row('Deal Review', 'project_created', 'fixed', 1000, 'contract_amount', 'customer', $dealReview->id),
            $this->row('Install', 'project_created', 'percent', 35, 'customer_portion'),
        ]))->assertSessionHas('warning', fn ($message) => str_contains($message, '1 project on Dynamic Financing is missing them'));
    }
}
