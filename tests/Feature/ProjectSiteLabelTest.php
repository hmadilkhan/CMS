<?php

namespace Tests\Feature;

use App\Models\Customer;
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
use App\Services\ProjectSiteLabelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Projects with the same customer name are told apart by a Site Label:
 * "Maria-Lopez - Oak Street". See ProjectSiteLabelService.
 */
class ProjectSiteLabelTest extends TestCase
{
    use RefreshDatabase;

    private array $basics;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        UserType::firstOrCreate(['name' => 'Admin']);
        $this->admin = User::factory()->create(['user_type_id' => 1]);
        $this->admin->syncRoles([Role::firstOrCreate(['name' => 'Super Admin'])]);
        $this->basics = $this->seedProjectBasics();
    }

    private function seedProjectBasics(): array
    {
        $department = Department::create(['id' => 1, 'name' => 'Deal Review']);
        SubDepartment::create(['id' => 1, 'department_id' => $department->id, 'name' => 'New Deals']);

        $employeeUser = User::factory()->create(['user_type_id' => 2]);
        $employeeUser->assignRole(Role::firstOrCreate(['name' => 'Employee']));
        Role::firstOrCreate(['name' => 'Service Manager']);
        $employee = Employee::create(['id' => 1, 'name' => 'Label Employee', 'code' => 'EMP-001', 'email' => 'employee@example.com', 'phone' => '555-100-1000', 'user_id' => $employeeUser->id]);
        $employee->department()->attach($department->id);

        $salesPartner = SalesPartner::create(['name' => 'Label Sales Partner']);
        $salesUser = User::factory()->create(['user_type_id' => 3, 'sales_partner_id' => $salesPartner->id]);
        $salesUser->syncRoles([Role::firstOrCreate(['name' => 'Sales Person'])]);

        $financeOption = FinanceOption::create(['name' => 'Cash', 'loan_id' => 0, 'holdback' => 0, 'dollar_watt_value' => 0, 'pto_restriction' => 0, 'no_of_days' => 0]);
        $inverter = InverterType::create(['name' => 'Label Inverter']);
        InverterTypeRate::create(['inverter_type_id' => $inverter->id, 'base_cost' => 1000, 'internal_base_cost' => 800, 'internal_labor_cost' => 200]);
        LaborCost::create(['cost' => 50]);
        $module = ModuleType::create(['inverter_type_id' => $inverter->id, 'name' => 'Label Module', 'value' => 400, 'amount' => 120, 'internal_module_cost' => 80]);

        return compact('salesPartner', 'salesUser', 'financeOption', 'inverter', 'module');
    }

    private function payload(array $overrides = []): array
    {
        return [
            'first_name' => 'Maria',
            'last_name' => 'Lopez',
            'street' => '4821 Oak Street',
            'city' => 'Pasadena',
            'state' => 'CA',
            'zipcode' => '91101',
            'phone' => '(626) 555-0141',
            'email' => 'maria.lopez@example.com',
            'panel_qty' => 10,
            'sold_date' => now()->toDateString(),
            'sales_partner_id' => $this->basics['salesPartner']->id,
            'sales_partner_user_id' => $this->basics['salesUser']->id,
            'inverter_type_id' => $this->basics['inverter']->id,
            'module_type_id' => $this->basics['module']->id,
            'inverter_qty' => 1,
            'module_qty' => 4000,
            'finance_option_id' => $this->basics['financeOption']->id,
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
            'notes' => 'Site label test.',
            ...$overrides,
        ];
    }

    private function create(array $overrides = [])
    {
        return $this->actingAs($this->admin)->post(route('customers.store'), $this->payload($overrides));
    }

    private function projectAt(string $street): Project
    {
        return Project::whereHas('customer', fn ($q) => $q->where('street', $street))->firstOrFail();
    }

    /** A project straight in the database, for the check and the backfill. */
    private function existing(string $first, string $last, string $street, array $customer = [], ?int $salesPartnerId = null): Project
    {
        static $code = 2000;
        $row = Customer::create([
            'first_name' => $first, 'last_name' => $last, 'street' => $street, 'city' => 'Anaheim', 'state' => 'CA', 'zipcode' => '92801',
            'phone' => '(714) 555-0'.(100 + $code % 900), 'email' => strtolower($first).$code.'@example.com',
            'sales_partner_id' => $salesPartnerId ?? $this->basics['salesPartner']->id, 'sold_date' => now()->toDateString(),
            'panel_qty' => 10, 'inverter_type_id' => $this->basics['inverter']->id, 'module_type_id' => $this->basics['module']->id,
            'inverter_qty' => 1, 'module_value' => 4000,
            ...$customer,
        ]);

        return Project::create(['customer_id' => $row->id, 'department_id' => 1, 'sub_department_id' => 1, 'project_name' => $first.'-'.$last, 'code' => (string) $code++]);
    }

    public function test_a_new_name_needs_no_label(): void
    {
        $this->create()->assertRedirect(route('customers.index'));

        $project = $this->projectAt('4821 Oak Street');
        $this->assertSame('Maria-Lopez', $project->project_name);
        $this->assertNull($project->site_label);
        $this->assertSame('#'.$project->code, $project->site_line);
    }

    public function test_a_new_project_with_a_used_name_gets_its_street_and_the_old_one_is_left_alone(): void
    {
        $this->create()->assertRedirect(route('customers.index'));

        // No label typed: the system gives the new project its street.
        $this->create(['street' => '33 Pine Avenue', 'city' => 'Glendora'])->assertRedirect(route('customers.index'));

        $second = $this->projectAt('33 Pine Avenue');
        $this->assertSame('Pine Avenue', $second->site_label);
        $this->assertSame('Maria-Lopez - Pine Avenue', $second->project_name);
        $this->assertSame('Maria Lopez - Pine Avenue', $second->display_name);
        $this->assertSame('Maria Lopez', $second->name_without_label);
        $this->assertSame('Pine Avenue · #'.$second->code, $second->site_line);

        // A typed label wins over the street.
        $this->create(['street' => '9 Elm Road', 'site_label' => 'ADU'])->assertRedirect(route('customers.index'));
        $this->assertSame('Maria-Lopez - ADU', $this->projectAt('9 Elm Road')->project_name);

        // The old project is never renamed, not even when it is edited and saved.
        $first = $this->projectAt('4821 Oak Street');
        $this->assertNull($first->site_label);
        $this->assertSame('Maria-Lopez', $first->project_name);

        $this->actingAs($this->admin)
            ->put(route('customers.update', $first->customer_id), $this->payload(['city' => 'Altadena']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Maria-Lopez', $first->fresh()->project_name);
        $this->assertSame('Altadena', $first->customer->fresh()->city);

        // Only a label somebody types changes it.
        $this->actingAs($this->admin)
            ->put(route('customers.update', $first->customer_id), $this->payload(['site_label' => 'Oak Street']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Maria-Lopez - Oak Street', $first->fresh()->project_name);
    }

    public function test_two_projects_of_one_name_cannot_share_a_label(): void
    {
        $this->create()->assertRedirect(route('customers.index'));
        $this->create(['street' => '33 Pine Avenue'])->assertRedirect(route('customers.index'));

        // Typed, or taken from the street: either way it may not repeat.
        $this->create(['street' => '9 Pine Avenue', 'site_label' => 'pine avenue'])->assertSessionHasErrors('site_label');
        $this->create(['street' => '33 Pine Avenue', 'email' => 'new.deal@example.com'])->assertSessionHasErrors('site_label');
        $this->create(['street' => '33 Pine Avenue', 'email' => 'new.deal@example.com', 'site_label' => '2nd Deal'])->assertRedirect(route('customers.index'));

        $this->assertEqualsCanonicalizing(
            ['Maria-Lopez', 'Maria-Lopez - Pine Avenue', 'Maria-Lopez - 2nd Deal'],
            Project::pluck('project_name')->all()
        );

        // An edit may not take another project's label either.
        $first = $this->projectAt('4821 Oak Street');
        $this->actingAs($this->admin)
            ->put(route('customers.update', $first->customer_id), $this->payload(['site_label' => 'Pine Avenue']))
            ->assertSessionHasErrors('site_label');
    }

    public function test_names_match_on_letters_only(): void
    {
        $this->create(['first_name' => 'Shu', 'last_name' => 'Hui-Yang'])->assertRedirect(route('customers.index'));
        $this->create(['first_name' => 'shu', 'last_name' => 'Hui Yang', 'street' => '9 Elm Road'])->assertRedirect(route('customers.index'));

        $this->assertSame('Elm Road', $this->projectAt('9 Elm Road')->site_label);
    }

    public function test_editing_keeps_the_label_and_a_request_without_the_field_does_not_clear_it(): void
    {
        $this->create()->assertRedirect(route('customers.index'));
        $this->create(['street' => '33 Pine Avenue', 'site_label' => 'Pine Avenue'])->assertRedirect(route('customers.index'));
        $second = $this->projectAt('33 Pine Avenue');

        $payload = $this->payload(['street' => '33 Pine Avenue', 'city' => 'Glendora']);
        unset($payload['site_label']);
        $this->actingAs($this->admin)->put(route('customers.update', $second->customer_id), $payload)->assertRedirect();
        $this->assertSame('Maria-Lopez - Pine Avenue', $second->fresh()->project_name);

        $this->actingAs($this->admin)
            ->put(route('customers.update', $second->customer_id), $this->payload(['street' => '33 Pine Avenue', 'site_label' => 'Pine Ave Unit B']))
            ->assertRedirect();
        $this->assertSame('Maria-Lopez - Pine Ave Unit B', $second->fresh()->project_name);
    }

    public function test_the_check_reports_name_email_and_phone_matches(): void
    {
        $same = $this->existing('Maria', 'Lopez', '4821 Oak Street', ['email' => 'maria.lopez@example.com', 'phone' => '(626) 555-0141']);
        $phoneOnly = $this->existing('Ana', 'Torres', '14 Lilac Road', ['phone' => '(562) 555-0177']);

        $this->actingAs($this->admin)
            ->getJson(route('customers.same-name-check', ['first_name' => 'Maria', 'last_name' => 'Lopez', 'email' => 'MARIA.LOPEZ@example.com', 'phone' => '6265550141', 'street' => '33 Pine Avenue']))
            ->assertOk()
            ->assertJsonPath('label_required', true)
            ->assertJsonPath('suggested_label', 'Pine Avenue')
            ->assertJsonPath('label_error', null)
            ->assertJsonPath('saved_as', 'Maria Lopez - Pine Avenue')
            ->assertJsonPath('matches.0.code', $same->code)
            ->assertJsonPath('matches.0.reasons', ['Same name', 'Same email', 'Same phone']);

        $this->actingAs($this->admin)
            ->getJson(route('customers.same-name-check', ['first_name' => 'Anna', 'last_name' => 'Torres', 'phone' => '(562) 555-0177']))
            ->assertJsonPath('label_required', false)
            ->assertJsonPath('matches.0.code', $phoneOnly->code)
            ->assertJsonPath('matches.0.reasons', ['Same phone']);

        // Its own project is not a duplicate of itself on the edit form.
        $this->actingAs($this->admin)
            ->getJson(route('customers.same-name-check', ['first_name' => 'Maria', 'last_name' => 'Lopez', 'customer_id' => $same->customer_id]))
            ->assertJsonPath('label_required', false)
            ->assertJsonCount(0, 'matches');

        // Editing a project whose name is shared: shown, but no label is forced.
        $twin = $this->existing('Maria', 'Lopez', '117 Birch Ave');
        $this->actingAs($this->admin)
            ->getJson(route('customers.same-name-check', ['first_name' => 'Maria', 'last_name' => 'Lopez', 'street' => '117 Birch Ave', 'customer_id' => $twin->customer_id]))
            ->assertJsonPath('editing', true)
            ->assertJsonPath('label_required', false)
            ->assertJsonPath('suggested_label', '')
            ->assertJsonPath('label_error', null)
            ->assertJsonPath('matches.0.code', $same->code);
    }

    public function test_the_check_does_not_describe_projects_the_user_cannot_open(): void
    {
        $otherPartner = SalesPartner::create(['name' => 'Other Partner']);
        $this->existing('Maria', 'Lopez', '4821 Oak Street', [], $otherPartner->id);

        $this->actingAs($this->basics['salesUser'])
            ->getJson(route('customers.same-name-check', ['first_name' => 'Maria', 'last_name' => 'Lopez', 'street' => '33 Pine Avenue']))
            ->assertOk()
            ->assertJsonPath('label_required', true)
            ->assertJsonPath('hidden', 1)
            ->assertJsonCount(0, 'matches')
            ->assertDontSee('Oak Street');
    }

    public function test_the_check_needs_a_customer_form_permission(): void
    {
        $employee = User::factory()->create(['user_type_id' => 2]);
        $employee->syncRoles([Role::firstOrCreate(['name' => 'Employee'])]);

        $this->actingAs($employee)->getJson(route('customers.same-name-check', ['first_name' => 'Maria']))->assertForbidden();
    }

    public function test_the_backfill_moves_hand_typed_labels_and_labels_same_name_projects(): void
    {
        $guan61 = $this->existing('Yunjiao', 'Guan - 61st Ave', '2912 61st Avenue');
        $guanBurl = $this->existing('Yunjiao', 'Guan', '457 Burlwood Avenue');
        $johnson = $this->existing('Stephen', 'Johnson (5475)', '5475 S Sepulveda Avenue');
        $nathan = $this->existing('Nathan - SB9', 'Wu', '339 N Magnolia St');
        $kimOld = $this->existing('Daniel', 'Kim', '920 Silver Way');
        $kimNew = $this->existing('Daniel', 'Kim', '920 Silver Way');
        $hyphen = $this->existing('Shu', 'Hui-Yang', '1 Main St');
        $alone = $this->existing('Priya', 'Shah', '3007 Java Road');

        $this->artisan('projects:site-labels', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('Guan - 61st Ave', $guan61->customer->fresh()->last_name);
        $this->assertNull($guan61->fresh()->site_label);

        $this->artisan('projects:site-labels')->assertSuccessful();

        $this->assertSame(['Guan', '61st Ave', 'Yunjiao-Guan - 61st Ave'], [$guan61->customer->fresh()->last_name, $guan61->fresh()->site_label, $guan61->fresh()->project_name]);
        $this->assertSame(['Burlwood Avenue', 'Yunjiao-Guan - Burlwood Avenue'], [$guanBurl->fresh()->site_label, $guanBurl->fresh()->project_name]);
        $this->assertSame(['Johnson', '5475'], [$johnson->customer->fresh()->last_name, $johnson->fresh()->site_label]);
        $this->assertSame(['Nathan', 'SB9', 'Nathan-Wu - SB9'], [$nathan->customer->fresh()->first_name, $nathan->fresh()->site_label, $nathan->fresh()->project_name]);

        // Same name AND same street: the older one gets it, the later one is left for a person.
        $this->assertSame('Silver Way', $kimOld->fresh()->site_label);
        $this->assertNull($kimNew->fresh()->site_label);

        $this->assertSame('Hui-Yang', $hyphen->customer->fresh()->last_name);
        $this->assertNull($hyphen->fresh()->site_label);
        $this->assertNull($alone->fresh()->site_label);

        // Running it again changes nothing.
        $this->artisan('projects:site-labels')->expectsOutputToContain('Labelled 0 project(s).')->assertSuccessful();
    }

    public function test_short_street_drops_the_house_number(): void
    {
        $this->assertSame('Oak Street', ProjectSiteLabelService::shortStreet('4821 Oak Street'));
        $this->assertSame('Sepulveda Ave', ProjectSiteLabelService::shortStreet('5475N Sepulveda Ave'));
        $this->assertSame('61st Avenue', ProjectSiteLabelService::shortStreet('2912 61st Avenue'));
        $this->assertSame('', ProjectSiteLabelService::shortStreet(null));
    }
}
