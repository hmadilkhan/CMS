<?php

namespace Tests\Unit;

use App\Models\Customer;
use App\Models\Project;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Project names are stored as first_name-last_name; display_name shows them
 * without that one dash and leaves every other dash alone.
 */
class ProjectDisplayNameTest extends TestCase
{
    public static function names(): array
    {
        return [
            'plain name' => ['Carol-DuBois', 'Carol', 'DuBois', 'Carol DuBois'],
            'address suffix keeps its dash' => ['Yunjiao-Guan - 61st Ave', 'Yunjiao', 'Guan', 'Yunjiao Guan - 61st Ave'],
            'hyphenated surname keeps its hyphen' => ['Shu-Hui-Yang', 'Shu', 'Hui-Yang', 'Shu Hui-Yang'],
            'name no longer matches the customer' => ['Old-Name', 'New', 'Name', 'Old Name'],
            'no customer' => ['Mary Ann-Smith', null, null, 'Mary Ann Smith'],
            'no dash at all' => ['Carol DuBois', 'Carol', 'DuBois', 'Carol DuBois'],
        ];
    }

    #[DataProvider('names')]
    public function test_display_name_drops_only_the_first_last_name_dash(string $stored, ?string $first, ?string $last, string $expected): void
    {
        $project = new Project(['project_name' => $stored]);
        $project->setRelation('customer', $first === null ? null : new Customer(['first_name' => $first, 'last_name' => $last]));

        $this->assertSame($expected, $project->display_name);
    }
}
