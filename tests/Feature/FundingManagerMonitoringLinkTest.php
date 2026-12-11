<?php

namespace Tests\Feature;

use App\Livewire\Project\ProjectFields\ViewFields;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Project;
use App\Models\SalesPartner;
use App\Models\SubDepartment;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A Funding Manager reads every department's fields, but may fill in one of
 * them: the Monitoring Link, on the department the project is in now
 * (Installation or Activation), and only while it is still empty.
 */
class FundingManagerMonitoringLinkTest extends TestCase
{
    use RefreshDatabase;

    private const INSTALLATION = 5;

    private const ACTIVATION = 10;

    private function user(string ...$roles): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);
        $user = User::factory()->create(['user_type_id' => 1]);
        foreach ($roles as $role) {
            $user->assignRole(Role::firstOrCreate(['name' => $role]));
        }

        return $user->fresh();
    }

    private function project(int $departmentId, ?string $monitoringLink = null): Project
    {
        foreach ([self::INSTALLATION => 'Installation', self::ACTIVATION => 'Activation'] as $id => $name) {
            Department::firstOrCreate(['id' => $id], ['name' => $name]);
            SubDepartment::firstOrCreate(['id' => $id], ['department_id' => $id, 'name' => $name]);
        }

        $customer = Customer::create([
            'first_name' => 'Funding',
            'last_name' => 'Customer',
            'street' => '8 Panel Way',
            'city' => 'Mesa',
            'state' => 'AZ',
            'zipcode' => '85201',
            'phone' => '555-222-1111',
            'email' => 'funding.customer@example.com',
            'sales_partner_id' => SalesPartner::create(['name' => 'Funding Sales Partner'])->id,
            'sold_date' => now()->toDateString(),
            'panel_qty' => 12,
            'inverter_qty' => 1,
        ]);

        return Project::create([
            'customer_id' => $customer->id,
            'department_id' => $departmentId,
            'sub_department_id' => $departmentId,
            'project_name' => 'Funding Project',
            'code' => '9301',
            'budget' => 30000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'monitoring_link' => $monitoringLink,
        ]);
    }

    public function test_a_funding_manager_fills_the_empty_link_in_the_current_department(): void
    {
        foreach ([self::INSTALLATION, self::ACTIVATION] as $departmentId) {
            $project = $this->project($departmentId);
            $before = $project->only(['project_name', 'department_id', 'sub_department_id']);

            Livewire::actingAs($this->user('Funding Manager'))
                ->test(ViewFields::class, ['project' => $project, 'departmentId' => $departmentId])
                ->assertSee('monitoring_link_entry')
                ->set('monitoringLink', '  https://monitor.example/site/7  ')
                ->call('saveMonitoringLink')
                ->assertHasNoErrors()
                ->assertDispatched('monitoring-link-updated')
                ->assertSee('Monitoring Link saved.');

            $project->refresh();
            $this->assertSame('https://monitor.example/site/7', $project->monitoring_link);
            $this->assertSame($before, $project->only(array_keys($before)));
            $project->forceDelete();
        }
    }

    public function test_a_funding_manager_beside_another_role_may_fill_it_too(): void
    {
        $project = $this->project(self::INSTALLATION);

        Livewire::actingAs($this->user('Funding Manager', 'Manager'))
            ->test(ViewFields::class, ['project' => $project, 'departmentId' => self::INSTALLATION])
            ->set('monitoringLink', 'https://monitor.example/site/8')
            ->call('saveMonitoringLink')
            ->assertHasNoErrors();

        $this->assertSame('https://monitor.example/site/8', $project->fresh()->monitoring_link);
    }

    public function test_an_empty_entry_is_refused(): void
    {
        $project = $this->project(self::INSTALLATION);

        Livewire::actingAs($this->user('Funding Manager'))
            ->test(ViewFields::class, ['project' => $project, 'departmentId' => self::INSTALLATION])
            ->set('monitoringLink', '   ')
            ->call('saveMonitoringLink')
            ->assertHasErrors(['monitoringLink' => 'required']);

        $this->assertNull($project->fresh()->monitoring_link);
    }

    public function test_a_link_already_on_file_stays_read_only(): void
    {
        $project = $this->project(self::INSTALLATION, 'https://monitor.example/old');

        Livewire::actingAs($this->user('Funding Manager'))
            ->test(ViewFields::class, ['project' => $project, 'departmentId' => self::INSTALLATION])
            ->assertDontSee('monitoring_link_entry')
            ->set('monitoringLink', 'https://monitor.example/new')
            ->call('saveMonitoringLink')
            ->assertForbidden();

        $this->assertSame('https://monitor.example/old', $project->fresh()->monitoring_link);
    }

    public function test_not_on_a_department_the_project_is_not_in(): void
    {
        $project = $this->project(self::ACTIVATION);

        Livewire::actingAs($this->user('Funding Manager'))
            ->test(ViewFields::class, ['project' => $project, 'departmentId' => self::INSTALLATION])
            ->assertDontSee('monitoring_link_entry')
            ->set('monitoringLink', 'https://monitor.example/site/9')
            ->call('saveMonitoringLink')
            ->assertForbidden();

        $this->assertNull($project->fresh()->monitoring_link);
    }

    public function test_other_roles_reading_the_fields_cannot_fill_it(): void
    {
        $project = $this->project(self::INSTALLATION);

        Livewire::actingAs($this->user('Employee'))
            ->test(ViewFields::class, ['project' => $project, 'departmentId' => self::INSTALLATION])
            ->assertDontSee('monitoring_link_entry')
            ->set('monitoringLink', 'https://monitor.example/site/10')
            ->call('saveMonitoringLink')
            ->assertForbidden();

        $this->assertNull($project->fresh()->monitoring_link);
    }
}
