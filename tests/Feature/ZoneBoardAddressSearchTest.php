<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Department;
use App\Models\Project;
use App\Models\SubDepartment;
use App\Models\User;
use App\Models\UserType;
use App\Models\Zone;
use App\Services\ZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Zones board's search box finds a project by its customer's address.
 */
class ZoneBoardAddressSearchTest extends TestCase
{
    use RefreshDatabase;

    private function fundingManager(): User
    {
        UserType::firstOrCreate(['name' => 'Admin']);
        $user = User::factory()->create(['user_type_id' => 1]);
        $role = Role::firstOrCreate(['name' => 'Funding Manager']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'View Zones']));
        $user->assignRole($role);

        return $user;
    }

    private function projectAt(string $name, array $address, string $zone = 'ntp'): Project
    {
        Department::firstOrCreate(['id' => 4], ['name' => 'Permitting']);
        SubDepartment::firstOrCreate(['id' => 1], ['department_id' => 4, 'name' => 'Permit Submitted']);

        $customer = Customer::create(['first_name' => $name, 'last_name' => 'Customer', 'sold_date' => now()->toDateString()] + $address);

        $project = Project::create([
            'customer_id' => $customer->id,
            'department_id' => 4,
            'sub_department_id' => 1,
            'project_name' => $name.' Project',
            'code' => (string) random_int(10000, 99999),
        ]);

        app(ZoneService::class)->move($project, Zone::where('slug', $zone)->value('id'));

        return $project;
    }

    public function test_the_board_search_matches_the_customer_address(): void
    {
        $this->actingAs($this->fundingManager());

        $this->projectAt('Alpha', ['street' => '12 Oak St', 'city' => 'Fresno', 'state' => 'CA', 'zipcode' => '93722']);
        $this->projectAt('Bravo', ['street' => '900 Pine Ave', 'city' => 'Austin', 'state' => 'TX', 'zipcode' => '73301']);

        foreach (['Oak St', 'fresno', '93722', '12 Oak St, Fresno, CA 93722', '12 Oak St Fresno'] as $term) {
            $this->get(route('zones.board', ['search' => $term]))
                ->assertOk()
                ->assertSee('Alpha Project')
                ->assertDontSee('Bravo Project');
        }

        // Name search still works alongside it.
        $this->get(route('zones.board', ['search' => 'Bravo']))
            ->assertOk()
            ->assertSee('Bravo Project')
            ->assertDontSee('Alpha Project');
    }

    /**
     * Pre NTP and Archived are boxes, not columns, so a match in one was
     * invisible: its badge kept showing the box's total. Under a search the
     * badge counts the matches, and the opened box lists them.
     */
    public function test_the_search_counts_matches_in_the_pre_ntp_and_archived_boxes(): void
    {
        $this->actingAs($this->fundingManager());

        $this->projectAt('Alpha', [], 'pre_ntp');
        $this->projectAt('Bravo', [], 'pre_ntp');
        $this->projectAt('Charlie', [], 'archived');
        $this->projectAt('Delta', [], 'archived');
        $this->projectAt('Echo', [], 'archived');

        $badge = fn (int $count) => '<span class="zone-archive-count">'.$count.'</span>';

        // No search: each badge is the box's total.
        $this->get(route('zones.board'))
            ->assertOk()
            ->assertSee($badge(2), false)
            ->assertSee($badge(3), false);

        // A match in Pre NTP only: its badge reads 1, Archived has none.
        $this->get(route('zones.board', ['search' => 'Alpha']))
            ->assertOk()
            ->assertSee($badge(1), false)
            ->assertDontSee($badge(2), false)
            ->assertDontSee($badge(3), false)
            ->assertDontSee('zone-archive-count">0', false);

        // A match in Archived only.
        $response = $this->get(route('zones.board', ['search' => 'Charlie']))->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), $badge(1)));

        // Opening the box with the search still on lists just the match.
        $this->get(route('zones.board', ['search' => 'Alpha', 'box' => 'pre_ntp']))
            ->assertOk()
            ->assertSee('Alpha Project')
            ->assertDontSee('Bravo Project');
    }
}
