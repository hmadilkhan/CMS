<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FinanceOption;
use App\Models\InverterType;
use App\Models\InverterTypeRate;
use App\Models\LaborCost;
use App\Models\ModuleType;
use App\Models\Project;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerProjectWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);

        $user = User::factory()->create(['user_type_id' => 1]);
        Role::firstOrCreate(['name' => 'Super Admin']);
        $user->assignRole('Super Admin');

        return $user;
    }

    private function seedProjectBasics(): array
    {
        $department = Department::create([
            'id' => 1,
            'name' => 'Deal Review',
        ]);
        $subDepartment = SubDepartment::create([
            'id' => 1,
            'department_id' => $department->id,
            'name' => 'New Deals',
        ]);

        $employeeUser = User::factory()->create(['user_type_id' => 2]);
        $employeeUser->assignRole(Role::firstOrCreate(['name' => 'Employee']));
        Role::firstOrCreate(['name' => 'Service Manager']);

        $employee = Employee::create([
            'id' => 1,
            'name' => 'Workflow Employee',
            'code' => 'EMP-001',
            'email' => 'employee@example.com',
            'phone' => '555-100-1000',
            'user_id' => $employeeUser->id,
        ]);
        $employee->department()->attach($department->id);

        $salesPartner = SalesPartner::create(['name' => 'Workflow Sales Partner']);

        $salesUser = User::factory()->create([
            'user_type_id' => 3,
            'sales_partner_id' => $salesPartner->id,
        ]);
        $salesUser->assignRole(Role::firstOrCreate(['name' => 'Sales Person']));

        $financeOption = FinanceOption::create([
            'name' => 'Cash',
            'loan_id' => 0,
            'holdback' => 0,
            'dollar_watt_value' => 0,
            'pto_restriction' => 0,
            'no_of_days' => 0,
        ]);

        $inverter = InverterType::create(['name' => 'Workflow Inverter']);
        InverterTypeRate::create([
            'inverter_type_id' => $inverter->id,
            'base_cost' => 1000,
            'internal_base_cost' => 800,
            'internal_labor_cost' => 200,
        ]);

        LaborCost::create(['cost' => 50]);

        $module = ModuleType::create([
            'inverter_type_id' => $inverter->id,
            'name' => 'Workflow Module',
            'value' => 400,
            'amount' => 120,
            'internal_module_cost' => 80,
        ]);

        return compact(
            'department',
            'subDepartment',
            'employee',
            'salesPartner',
            'salesUser',
            'financeOption',
            'inverter',
            'module'
        );
    }

    private function validCustomerPayload(array $basics): array
    {
        return [
            'first_name' => 'Workflow',
            'last_name' => 'Customer',
            'street' => '123 Solar St',
            'city' => 'Phoenix',
            'state' => 'AZ',
            'zipcode' => '85001',
            'phone' => '555-200-2000',
            'email' => 'workflow.customer@example.com',
            'panel_qty' => 10,
            'sold_date' => now()->toDateString(),
            'sales_partner_id' => $basics['salesPartner']->id,
            'sales_partner_user_id' => $basics['salesUser']->id,
            'inverter_type_id' => $basics['inverter']->id,
            'module_type_id' => $basics['module']->id,
            'inverter_qty' => 1,
            'module_qty' => 4000,
            'finance_option_id' => $basics['financeOption']->id,
            'contract_amount' => 25000,
            'redline_costs' => 18000,
            'commission' => 1500,
            'dealer_fee' => 0,
            'dealer_fee_amount' => 0,
            'adders_amount' => 0,
            'overwrite_base_price' => 0,
            'overwrite_panel_price' => 0,
            'sold_production_value' => 5000,
            'adu' => 0,
            'notes' => 'Workflow test customer.',
        ];
    }

    public function test_customer_creation_creates_customer_finance_project_and_initial_task(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();

        $response = $this->actingAs($admin)->post(route('customers.store'), $this->validCustomerPayload($basics));

        $this->assertTrue($response->isRedirect(), $response->getContent());
        $response->assertRedirect(route('customers.index'));

        $customer = Customer::where('email', 'workflow.customer@example.com')->first();
        $this->assertNotNull($customer);

        $this->assertDatabaseHas('customer_finances', [
            'customer_id' => $customer->id,
            'finance_option_id' => $basics['financeOption']->id,
        ]);

        $project = Project::where('customer_id', $customer->id)->first();
        $this->assertNotNull($project);
        $this->assertSame('Workflow-Customer', $project->project_name);
        $this->assertSame($basics['subDepartment']->id, $project->sub_department_id);

        $this->assertDatabaseHas('tasks', [
            'project_id' => $project->id,
            'employee_id' => 1,
            'department_id' => $basics['department']->id,
            'sub_department_id' => $basics['subDepartment']->id,
            'status' => 'In-Progress',
        ]);
    }

    public function test_customer_phone_is_stored_in_us_format(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();

        $this->actingAs($admin)->post(route('customers.store'), [
            ...$this->validCustomerPayload($basics),
            'phone' => '+1 909-630-2052',
        ])->assertRedirect(route('customers.index'));

        $this->assertDatabaseHas('customers', [
            'email' => 'workflow.customer@example.com',
            'phone' => '(909) 630-2052',
        ]);
    }

    public function test_customer_phone_must_be_ten_digits(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();

        $this->actingAs($admin)->post(route('customers.store'), [
            ...$this->validCustomerPayload($basics),
            'phone' => '62-320-4940',
        ])->assertSessionHasErrors('phone');

        $this->assertDatabaseMissing('customers', ['email' => 'workflow.customer@example.com']);
    }

    public function test_editing_a_customer_with_an_old_phone_still_works_until_the_phone_is_changed(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $payload = $this->validCustomerPayload($basics);

        $this->actingAs($admin)->post(route('customers.store'), $payload)->assertRedirect(route('customers.index'));

        $customer = Customer::where('email', 'workflow.customer@example.com')->firstOrFail();
        Customer::where('id', $customer->id)->update(['phone' => '62-320-4940']);

        // Phone left alone: the edit goes through and the old value is kept as it was.
        $this->actingAs($admin)
            ->put(route('customers.update', $customer), [...$payload, 'phone' => '62-320-4940', 'city' => 'Tempe'])
            ->assertSessionHasNoErrors();

        $customer->refresh();
        $this->assertSame('Tempe', $customer->city);
        $this->assertSame('62-320-4940', $customer->phone);

        // Phone changed: it has to be a real number now.
        $this->actingAs($admin)
            ->put(route('customers.update', $customer), [...$payload, 'phone' => '62-320-4941'])
            ->assertSessionHasErrors('phone');

        $this->actingAs($admin)
            ->put(route('customers.update', $customer), [...$payload, 'phone' => '6232049400'])
            ->assertSessionHasNoErrors();

        $this->assertSame('(623) 204-9400', $customer->fresh()->phone);
    }

    private function prepaidPpa(): FinanceOption
    {
        return $this->tpoSplitOption('Prepaid PPA');
    }

    /** An option with "TPO Credit Split" = Yes in the finance option editor. */
    private function tpoSplitOption(string $name): FinanceOption
    {
        return FinanceOption::create([
            'name' => $name,
            'loan_id' => 0,
            'holdback' => 0,
            'dollar_watt_value' => 0,
            'pto_restriction' => 0,
            'no_of_days' => 0,
            'uses_tpo_split' => true,
        ]);
    }

    public function test_any_option_switched_to_tpo_credit_split_collects_the_two_credits(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $option = $this->tpoSplitOption('Brand New Lender');

        // The customer form learns it from the option itself, not from its id.
        $this->actingAs($admin)->get(route('customers.create'))
            ->assertOk()
            ->assertSee('data-tpo-split="1"', false)
            ->assertDontSee('data-dealer-fee-base="customer_portion"', false);

        // Its script charges the dealer fee on the Customer Portion only for an
        // option whose Dealer Fee Base says so.
        $option->update(['dealer_fee_base' => 'customer_portion']);
        $this->actingAs($admin)->get(route('customers.create'))
            ->assertSee('data-dealer-fee-base="customer_portion"', false);

        $this->actingAs($admin)->post(route('customers.store'), [
            ...$this->validCustomerPayload($basics),
            'finance_option_id' => $option->id,
        ])->assertSessionHasErrors(['solar_tpo_credit', 'battery_tpo_credit']);

        $this->actingAs($admin)->post(route('customers.store'), [
            ...$this->validCustomerPayload($basics),
            'finance_option_id' => $option->id,
            'solar_tpo_credit' => 6000,
            'battery_tpo_credit' => 4000.50,
        ])->assertRedirect(route('customers.index'));

        $finance = Customer::where('email', 'workflow.customer@example.com')->firstOrFail()->finances;
        $this->assertEquals(10000.50, $finance->third_party_credit);
        $this->assertEquals(14999.50, $finance->customer_portion);
        $this->assertTrue($finance->tpo_split);
    }

    public function test_an_option_left_on_no_does_not_collect_tpo_credits(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $option = $this->tpoSplitOption('Plain Lender');
        $option->update(['uses_tpo_split' => false]);

        $this->actingAs($admin)->post(route('customers.store'), [
            ...$this->validCustomerPayload($basics),
            'finance_option_id' => $option->id,
        ])->assertRedirect(route('customers.index'));

        $finance = Customer::where('email', 'workflow.customer@example.com')->firstOrFail()->finances;
        $this->assertEquals(0, $finance->customer_portion);
    }

    public function test_a_new_customer_enters_solar_and_battery_tpo_credits(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();

        $this->actingAs($admin)->post(route('customers.store'), [
            ...$this->validCustomerPayload($basics),
            'finance_option_id' => $this->prepaidPpa()->id,
            'solar_tpo_credit' => 6000,
            'battery_tpo_credit' => 4000.50,
            // The form's read-only figure is not trusted - the server works it out.
            'customer_portion' => 1,
        ])->assertRedirect(route('customers.index'));

        $finance = Customer::where('email', 'workflow.customer@example.com')->firstOrFail()->finances;

        $this->assertEquals(6000, $finance->solar_tpo_credit);
        $this->assertEquals(4000.50, $finance->battery_tpo_credit);
        $this->assertEquals(10000.50, $finance->third_party_credit);
        $this->assertEquals(14999.50, $finance->customer_portion);
        $this->assertTrue($finance->tpo_split);
    }

    public function test_both_tpo_credits_are_required_for_an_option_that_splits_the_contract(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();

        $this->actingAs($admin)->post(route('customers.store'), [
            ...$this->validCustomerPayload($basics),
            'finance_option_id' => $this->prepaidPpa()->id,
            'third_party_credit' => 5000,
        ])->assertSessionHasErrors(['solar_tpo_credit', 'battery_tpo_credit']);
    }

    public function test_a_customer_saved_before_the_split_keeps_its_single_third_party_credit(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $payload = [...$this->validCustomerPayload($basics), 'finance_option_id' => $this->prepaidPpa()->id];

        $this->actingAs($admin)->post(route('customers.store'), [...$payload, 'solar_tpo_credit' => 0, 'battery_tpo_credit' => 0])
            ->assertRedirect(route('customers.index'));
        $customer = Customer::where('email', 'workflow.customer@example.com')->firstOrFail();

        // What a row saved before this change looks like.
        CustomerFinance::where('customer_id', $customer->id)->update([
            'third_party_credit' => 7000,
            'customer_portion' => 18000,
            'tpo_split' => false,
        ]);

        $this->actingAs($admin)->get(route('customers.edit', $customer))
            ->assertOk()
            ->assertSee('name="third_party_credit"', false)
            ->assertDontSee('name="solar_tpo_credit"', false);

        // Sending the split fields anyway does not turn it into a split row.
        $this->actingAs($admin)->put(route('customers.update', $customer), [
            ...$payload,
            'third_party_credit' => 8000,
            'solar_tpo_credit' => 500,
            'battery_tpo_credit' => 500,
        ])->assertSessionHasNoErrors();

        $finance = CustomerFinance::where('customer_id', $customer->id)->firstOrFail();
        $this->assertEquals(8000, $finance->third_party_credit);
        $this->assertEquals(0, $finance->solar_tpo_credit);
        $this->assertEquals(0, $finance->battery_tpo_credit);
        $this->assertEquals(17000, $finance->customer_portion);
        $this->assertFalse($finance->tpo_split);
    }

    public function test_an_old_customer_without_a_credit_gets_the_split_fields(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();

        $this->actingAs($admin)->post(route('customers.store'), $this->validCustomerPayload($basics))
            ->assertRedirect(route('customers.index'));
        $customer = Customer::where('email', 'workflow.customer@example.com')->firstOrFail();
        CustomerFinance::where('customer_id', $customer->id)->update(['tpo_split' => false]);

        $this->actingAs($admin)->get(route('customers.edit', $customer))
            ->assertOk()
            ->assertSee('name="solar_tpo_credit"', false)
            ->assertSee('name="battery_tpo_credit"', false)
            ->assertDontSee('name="third_party_credit"', false);
    }

    public function test_an_option_that_does_not_split_the_contract_clears_the_credits(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $ppa = $this->prepaidPpa();

        $this->actingAs($admin)->post(route('customers.store'), [
            ...$this->validCustomerPayload($basics),
            'finance_option_id' => $ppa->id,
            'solar_tpo_credit' => 6000,
            'battery_tpo_credit' => 4000,
        ])->assertRedirect(route('customers.index'));
        $customer = Customer::where('email', 'workflow.customer@example.com')->firstOrFail();

        $this->actingAs($admin)
            ->put(route('customers.update', $customer), $this->validCustomerPayload($basics))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('customer_finances', [
            'customer_id' => $customer->id,
            'third_party_credit' => 0,
            'solar_tpo_credit' => 0,
            'battery_tpo_credit' => 0,
            'customer_portion' => 0,
        ]);
    }

    public function test_the_intake_form_keeps_customer_portion_in_step_with_the_contract(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $payload = [...$this->validCustomerPayload($basics), 'finance_option_id' => $this->prepaidPpa()->id];

        $this->actingAs($admin)->post(route('customers.store'), [
            ...$payload,
            'solar_tpo_credit' => 6000,
            'battery_tpo_credit' => 4000,
        ])->assertRedirect(route('customers.index'));
        $customer = Customer::where('email', 'workflow.customer@example.com')->firstOrFail();

        // Its script charges Wheelhouse's dealer fee on contract minus this credit.
        $this->actingAs($basics['salesUser'])
            ->get(route('intake-form.edit', $customer->id))
            ->assertOk()
            ->assertSee('data-tpo-credit="10000.00"', false);

        // The intake form has no credit fields: the credit on file is kept and
        // Customer Portion follows the new contract amount.
        $this->actingAs($basics['salesUser'])
            ->put(route('intake-form.update', $customer->id), [...$payload, 'contract_amount' => 30000])
            ->assertRedirect(route('intake-form.index'));

        $finance = CustomerFinance::where('customer_id', $customer->id)->firstOrFail();
        $this->assertEquals(10000, $finance->third_party_credit);
        $this->assertEquals(6000, $finance->solar_tpo_credit);
        $this->assertEquals(20000, $finance->customer_portion);

        $this->actingAs($basics['salesUser'])
            ->put(route('intake-form.update', $customer->id), $this->validCustomerPayload($basics))
            ->assertRedirect(route('intake-form.index'));

        $this->assertDatabaseHas('customer_finances', [
            'customer_id' => $customer->id,
            'third_party_credit' => 0,
            'solar_tpo_credit' => 0,
            'battery_tpo_credit' => 0,
            'customer_portion' => 0,
        ]);
    }

    /**
     * The project page's adders form holds only the adders - the finance boxes
     * sit outside it - but Enter in its Amount box submits it. That used to
     * write the absent finance fields as 0 over the deal.
     */
    public function test_submitting_the_project_adders_form_leaves_the_deal_alone(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();

        $this->actingAs($admin)->post(route('customers.store'), $this->validCustomerPayload($basics))
            ->assertRedirect(route('customers.index'));
        $customer = Customer::where('email', 'workflow.customer@example.com')->firstOrFail();
        $project = Project::where('customer_id', $customer->id)->firstOrFail();

        // Exactly what the form posts for a project with no adders yet.
        $this->actingAs($admin)->post(route('projects.adders'), [
            'project_id' => $project->id,
            'customer_id' => $customer->id,
            'finance_option_id' => $basics['financeOption']->id,
            'amount' => '500',
        ])->assertRedirect(route('projects.show', $project->id));

        $this->assertDatabaseHas('customer_finances', [
            'customer_id' => $customer->id,
            'finance_option_id' => $basics['financeOption']->id,
            'contract_amount' => 25000,
            'redline_costs' => 18000,
            'commission' => 1500,
        ]);
    }

    public function test_customer_creation_requires_core_fields(): void
    {
        $admin = $this->superAdmin();

        $response = $this->actingAs($admin)->post(route('customers.store'), []);

        $response->assertSessionHasErrors([
            'first_name',
            'last_name',
            'street',
            'city',
            'state',
            'zipcode',
            'phone',
            'email',
            'panel_qty',
            'sold_date',
            'sales_partner_id',
            'inverter_type_id',
            'module_type_id',
            'inverter_qty',
            'finance_option_id',
            'contract_amount',
            'redline_costs',
            'commission',
            'dealer_fee',
            'sales_partner_user_id',
        ]);
    }

    /**
     * Deleting a finance option retires it: customers who already carry it
     * keep it (board, project page, edit form), but no customer can be given
     * it any more. Before, the relation skipped deleted options and the board
     * crashed on `->finance->name` for every old project.
     */
    public function test_a_deleted_finance_option_stays_on_old_customers_but_cannot_be_given_to_new_ones(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $payload = $this->validCustomerPayload($basics);
        $retired = FinanceOption::create([
            'name' => 'Retired Loan',
            'loan_id' => 0,
            'holdback' => 0,
            'dollar_watt_value' => 0,
            'pto_restriction' => 0,
            'no_of_days' => 0,
        ]);

        $this->actingAs($admin)
            ->post(route('customers.store'), [...$payload, 'finance_option_id' => $retired->id])
            ->assertRedirect(route('customers.index'));
        $old = Customer::where('email', 'workflow.customer@example.com')->firstOrFail();
        $project = Project::where('customer_id', $old->id)->firstOrFail();

        $this->actingAs($admin)
            ->post(route('customers.store'), [...$payload, 'last_name' => 'Other', 'email' => 'other.customer@example.com'])
            ->assertRedirect(route('customers.index'));
        $other = Customer::where('email', 'other.customer@example.com')->firstOrFail();

        $this->actingAs($admin)->post(route('finance.option.delete'), ['id' => $retired->id])->assertJson(['status' => 200]);
        $this->assertSoftDeleted('finance_options', ['id' => $retired->id]);

        // The old customer and its project still read the option.
        $this->assertSame('Retired Loan', $old->fresh()->finances->finance->name);
        $this->actingAs($admin)->get(route('projects.show', $project))->assertOk()->assertSee('Retired Loan');
        // syncRoles: the factory also hands the user Employee, and the board
        // scopes by the first role name.
        $admin->syncRoles([Role::firstOrCreate(['name' => 'Super Admin'])]);
        $admin = $admin->fresh();
        $this->actingAs($admin)->post(route('projects.list'), ['id' => $basics['department']->id])->assertOk()->assertSee('Retired Loan');

        // Its edit form still offers it, marked deleted, and saving keeps it.
        $this->actingAs($admin)->get(route('customers.edit', $old))->assertOk()->assertSee('Retired Loan (deleted)');
        $this->actingAs($admin)
            ->put(route('customers.update', $old), [...$payload, 'finance_option_id' => $retired->id, 'city' => 'Tempe'])
            ->assertSessionHasNoErrors();
        $this->assertSame($retired->id, (int) $old->fresh()->finances->finance_option_id);
        $this->assertSame('Tempe', $old->fresh()->city);

        // Nobody else can be given it: not a new customer, not another existing one.
        $this->actingAs($admin)->get(route('customers.create'))->assertOk()->assertDontSee('Retired Loan');
        $this->actingAs($admin)->get(route('customers.edit', $other))->assertOk()->assertDontSee('Retired Loan');
        $this->actingAs($admin)
            ->post(route('customers.store'), [...$payload, 'email' => 'new.customer@example.com', 'finance_option_id' => $retired->id])
            ->assertSessionHasErrors(['finance_option_id' => 'This finance option has been deleted and can no longer be selected.']);
        $this->actingAs($admin)
            ->put(route('customers.update', $other), [...$payload, 'last_name' => 'Other', 'email' => 'other.customer@example.com', 'finance_option_id' => $retired->id])
            ->assertSessionHasErrors('finance_option_id');
        $this->assertSame($basics['financeOption']->id, (int) $other->fresh()->finances->finance_option_id);
    }

    public function test_project_creation_creates_initial_task_and_project_detail_opens(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();

        $customer = Customer::create([
            'first_name' => 'Project',
            'last_name' => 'Customer',
            'street' => '456 Project Ave',
            'city' => 'Tempe',
            'state' => 'AZ',
            'zipcode' => '85281',
            'phone' => '555-300-3000',
            'email' => 'project.customer@example.com',
            'sales_partner_id' => $basics['salesPartner']->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 12,
            'inverter_type_id' => $basics['inverter']->id,
            'module_type_id' => $basics['module']->id,
            'inverter_qty' => 1,
            'module_value' => 4800,
        ]);

        CustomerFinance::create([
            'customer_id' => $customer->id,
            'finance_option_id' => $basics['financeOption']->id,
            'contract_amount' => 30000,
            'redline_costs' => 20000,
            'adders' => 0,
            'commission' => 2000,
            'dealer_fee' => 0,
            'dealer_fee_amount' => 0,
            'module_type_cost' => 120,
            'inverter_base_cost' => 1000,
        ]);

        $response = $this->actingAs($admin)->post(route('projects.store'), [
            'project_name' => 'Workflow Project',
            'budget' => 30000,
            'customer_id' => $customer->id,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'assigntask' => $basics['employee']->id,
        ]);

        $response
            ->assertOk()
            ->assertJson([
                'status' => 200,
                'messsage' => 'Project created successfully',
            ]);

        $project = Project::where('project_name', 'Workflow Project')->first();
        $this->assertNotNull($project);

        $this->assertDatabaseHas('tasks', [
            'project_id' => $project->id,
            'employee_id' => $basics['employee']->id,
            'department_id' => $basics['department']->id,
            'sub_department_id' => $basics['subDepartment']->id,
            'status' => 'In-Progress',
        ]);

        $this->actingAs($admin)->get(route('projects.show', $project))->assertOk();
    }

    public function test_a_new_construction_customer_starts_in_new_deals_with_the_flag_on_its_project(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        // A New Construction lane placed first must never be the starting lane.
        SubDepartment::create(['department_id' => 1, 'name' => SubDepartment::NEW_CONSTRUCTION, 'order' => -1]);

        $this->actingAs($admin)
            ->post(route('customers.store'), [...$this->validCustomerPayload($basics), 'adu' => 1])
            ->assertRedirect(route('customers.index'));

        $project = Project::whereHas('customer', fn ($q) => $q->where('email', 'workflow.customer@example.com'))->first();
        $this->assertSame($basics['subDepartment']->id, $project->sub_department_id);
        $this->assertSame(1, (int) $project->is_adu);
        $this->assertDatabaseHas('tasks', ['project_id' => $project->id, 'sub_department_id' => $basics['subDepartment']->id]);
    }

    public function test_editing_a_customer_sets_the_project_flag_and_keeps_the_lane(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $holds = SubDepartment::create(['department_id' => 1, 'name' => 'Sales Holds From Engineering', 'order' => 2]);
        $payload = $this->validCustomerPayload($basics);

        $this->actingAs($admin)->post(route('customers.store'), $payload)->assertRedirect(route('customers.index'));
        $customer = Customer::where('email', 'workflow.customer@example.com')->first();
        $project = $customer->project()->first();
        $project->update(['sub_department_id' => $holds->id]);

        $this->actingAs($admin)
            ->put(route('customers.update', $customer), [...$payload, 'adu' => 1])
            ->assertRedirect(route('customers.index'));

        $project->refresh();
        $this->assertSame(1, (int) $project->is_adu);
        $this->assertSame($holds->id, $project->sub_department_id, 'Editing the customer must not move the project out of its lane.');

        // A request without the field keeps the flag on file.
        $withoutFlag = $payload;
        unset($withoutFlag['adu']);
        $this->actingAs($admin)->put(route('customers.update', $customer), $withoutFlag)->assertRedirect(route('customers.index'));
        $this->assertSame(1, (int) $project->fresh()->is_adu);

        $this->actingAs($admin)->put(route('customers.update', $customer), [...$payload, 'adu' => 0]);
        $this->assertSame(0, (int) $project->fresh()->is_adu);
    }

    public function test_editing_a_customer_whose_project_sits_in_a_switched_off_lane_moves_it_to_new_deals(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $retired = SubDepartment::create(['department_id' => 1, 'name' => SubDepartment::NEW_CONSTRUCTION, 'order' => 3, 'is_active' => false]);
        $payload = $this->validCustomerPayload($basics);

        $this->actingAs($admin)->post(route('customers.store'), $payload);
        $customer = Customer::where('email', 'workflow.customer@example.com')->first();
        $project = $customer->project()->first();
        $project->update(['sub_department_id' => $retired->id]);
        $project->task()->update(['sub_department_id' => $retired->id]);

        $this->actingAs($admin)->put(route('customers.update', $customer), $payload)->assertRedirect(route('customers.index'));

        $this->assertSame($basics['subDepartment']->id, $project->fresh()->sub_department_id);
        $this->assertDatabaseHas('tasks', ['project_id' => $project->id, 'sub_department_id' => $basics['subDepartment']->id]);
    }

    public function test_the_project_page_shows_the_new_construction_chip_only_on_flagged_projects(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();

        $this->actingAs($admin)->post(route('customers.store'), [...$this->validCustomerPayload($basics), 'adu' => 1]);
        $project = Project::latest('id')->first();

        $this->actingAs($admin)->get(route('projects.show', $project))
            ->assertOk()
            ->assertSee('project-site-chip is-new-construction', false);

        $project->update(['is_adu' => 0]);
        $this->actingAs($admin)->get(route('projects.show', $project))
            ->assertOk()
            ->assertDontSee('project-site-chip is-new-construction', false);
    }

    public function test_the_project_page_offers_guest_links_to_permitted_users(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'Project Guest Links', 'guard_name' => 'web']);

        $this->actingAs($admin)->post(route('customers.store'), $this->validCustomerPayload($basics));
        $project = Project::latest('id')->first();
        $link = app(\App\Services\ProjectGuestLinkService::class)->create($project, $admin, 'Roof Crew', 30);

        $this->actingAs($admin)->get(route('projects.show', $project))
            ->assertOk()
            ->assertSee('data-bs-target="#guestLinksModal"', false)
            ->assertSee('Roof Crew')
            ->assertSee(route('guest.project', $link->token()), false);

        // A user without the permission gets neither the button nor the window.
        $partner = $basics['salesUser'];
        $project->update(['sales_partner_user_id' => $partner->id]);
        $this->actingAs($partner)->get(route('projects.show', $project))
            ->assertOk()
            ->assertDontSee('guestLinksModal', false);
    }

    public function test_the_board_fragment_hides_new_construction_and_reports_the_count(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $payload = $this->validCustomerPayload($basics);

        $this->actingAs($admin)->post(route('customers.store'), [...$payload, 'first_name' => 'Plainjob', 'adu' => 0]);
        $this->actingAs($admin)->post(route('customers.store'), [...$payload, 'first_name' => 'Builderjob', 'email' => 'builder.job@example.com', 'adu' => 1]);
        $this->assertSame(1, Project::where('is_adu', 1)->count());

        $admin->syncRoles([Role::firstOrCreate(['name' => 'Super Admin'])]);
        $admin = $admin->fresh();

        $this->actingAs($admin)->post(route('projects.list'), ['id' => $basics['department']->id])
            ->assertOk()->assertSee('Plainjob')->assertSee('Builderjob')
            ->assertSee('id="projectListHiddenNc" data-count="0"', false);

        $this->actingAs($admin)->post(route('projects.list'), ['id' => $basics['department']->id, 'hide_nc' => 1])
            ->assertOk()->assertSee('Plainjob')->assertDontSee('Builderjob')
            ->assertSee('id="projectListHiddenNc" data-count="1"', false);
    }

    /** The Pre-Inspection lane's card opens the project on its PTO tab, where the MSA request is filed. */
    public function test_the_pre_inspection_lane_card_opens_the_pto_tab(): void
    {
        $admin = $this->superAdmin();
        $basics = $this->seedProjectBasics();
        $this->actingAs($admin)->post(route('customers.store'), [...$this->validCustomerPayload($basics), 'first_name' => 'Lanecard']);
        $project = Project::latest('id')->first();
        $project->update(['solar_install_date' => now()->toDateString(), 'pre_inspection_lane_at' => now()]);

        Department::firstOrCreate(['id' => 7], ['name' => 'PTO']);
        SubDepartment::firstOrCreate(['id' => 21], ['department_id' => 7, 'name' => 'Pre-Inspection']);
        $admin->syncRoles([Role::firstOrCreate(['name' => 'Super Admin'])]);

        $this->actingAs($admin->fresh())->post(route('projects.list'), ['id' => 7])
            ->assertOk()
            ->assertSee(url('projects/'.$project->id.'/ghost').'?department=7', false);
    }
}
