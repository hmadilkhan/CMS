<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerFinance;
use App\Models\Department;
use App\Models\FinanceOption;
use App\Models\Project;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\Task;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The project header shows a "Monitoring Site" button beside the #code once the
 * Monitoring Link (an Installation field) is filled in. It opens that link.
 */
class ProjectMonitoringSiteButtonTest extends TestCase
{
    use RefreshDatabase;

    private function viewer(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);

        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Finance']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View Project']));
        $user->assignRole($role);

        return $user->fresh();
    }

    private function project(?string $monitoringLink): Project
    {
        Department::firstOrCreate(['id' => 1], ['name' => 'Deal Review']);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 1, 'name' => 'New Deals']);
        Role::firstOrCreate(['name' => 'Service Manager']);

        $customer = Customer::create([
            'first_name' => 'Monitor',
            'last_name' => 'Customer',
            'street' => '8 Panel Way',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '555-222-1111',
            'email' => 'monitor.customer@example.com',
            'sales_partner_id' => SalesPartner::create(['name' => 'Monitor Sales Partner'])->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 12,
            'inverter_qty' => 1,
        ]);

        CustomerFinance::create([
            'customer_id' => $customer->id,
            'finance_option_id' => FinanceOption::create(['name' => 'Cash', 'loan_id' => 0, 'holdback' => 0, 'dollar_watt_value' => 0, 'pto_restriction' => 0, 'no_of_days' => 0])->id,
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
            'department_id' => 1,
            'sub_department_id' => 1,
            'project_name' => 'Monitor Project',
            'code' => '9201',
            'budget' => 30000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'monitoring_link' => $monitoringLink,
        ]);

        Task::create([
            'project_id' => $project->id,
            'department_id' => 1,
            'sub_department_id' => 1,
            'status' => 'In-Progress',
        ]);

        return $project;
    }

    public function test_the_button_opens_the_monitoring_link_once_it_is_entered(): void
    {
        $project = $this->project('https://mysolarweb.example/site/1564');

        $html = $this->actingAs($this->viewer())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->assertSee('Monitoring Site')
            ->assertSee('href="https://mysolarweb.example/site/1564" target="_blank"', false)
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/id="projectMonitoringSite"[^>]*\shidden\s*>/', $html);
    }

    public function test_the_button_is_hidden_until_there_is_a_link(): void
    {
        $project = $this->project(null);

        $html = $this->actingAs($this->viewer())
            ->get(route('projects.show', $project->id))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/id="projectMonitoringSite"[^>]*\shidden\s*>/', $html);
    }

    public function test_the_link_is_made_safe_for_an_href(): void
    {
        $url = fn (?string $link) => (new Project(['monitoring_link' => $link]))->monitoring_url;

        $this->assertNull($url(null));
        $this->assertNull($url('   '));
        $this->assertSame('https://mysolarweb.com/site/9', $url('mysolarweb.com/site/9'));
        $this->assertSame('http://monitor.example/x', $url(' http://monitor.example/x '));
        $this->assertNull($url('javascript:alert(1)'));
        $this->assertNull($url('data:text/html,hi'));
        // Values found in the field on production that are not links.
        $this->assertNull($url('N/A'));
        $this->assertNull($url('6381427'));
        $this->assertSame(
            'https://powerhub.energy.tesla.com/site/b113c424',
            $url('https://powerhub.energy.tesla.com/site/b113c424')
        );
    }
}
