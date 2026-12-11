<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\Task;
use App\Services\ZoneService;
use Illuminate\Console\Command;

/**
 * The one-off that puts the projects archived in operations on the funding
 * board's Archived view.
 *
 * `zones:backfill` placed every active project and left the operations Archive
 * out on purpose, so a project archived there before the Zones module existed
 * - or archived without ever being enrolled - has no zone and the Funding
 * Manager cannot find it anywhere, the Archived view and its search included.
 * The client asked for those to appear under Archived.
 *
 * Like `zones:backfill` it never touches a project that already has a zone (a
 * Funding Manager's own placement outranks it), raises no finance milestone,
 * and changes nothing about how projects get their zone from now on.
 *
 * Safe to run twice: the second run finds nothing left to place.
 */
class BackfillArchivedProjectZones extends Command
{
    protected $signature = 'zones:backfill-archive
        {--dry-run : Show what would be placed without writing anything}
        {--limit= : Stop after this many projects}';

    protected $description = 'Put projects archived in operations, with no zone, into the Archived zone.';

    public function handle(ZoneService $zones): int
    {
        $archive = $zones->archiveZone();

        if (! $archive) {
            $this->error('There is no Archived zone.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $departmentId = (int) config('zones.operations_archive_department_id', 9);

        $query = Project::query()
            ->whereNull('zone_id')
            ->shownInZones()
            ->where('department_id', $departmentId)
            ->orderBy('id');

        if ($limit = $this->option('limit')) {
            $query->limit((int) $limit);
        }

        $placed = 0;

        foreach ($query->cursor() as $project) {
            $placed++;

            if ($dryRun) {
                continue;
            }

            $zones->backfill(
                $project,
                $archive,
                $this->archivedAt($project),
                'Placed in the Archived zone: archived in operations.'
            );
        }

        $this->info(sprintf(
            '%s %d project(s) archived in operations into the %s zone.',
            $dryRun ? 'Would place' : 'Placed',
            $placed,
            $archive->name
        ));

        return self::SUCCESS;
    }

    /**
     * When the project was archived in operations, so the card's "in this zone"
     * reads as the age of the archive rather than the day this command ran: the
     * first task opened for it in the archive department, else the moment it
     * left its last department, else null (now).
     */
    private function archivedAt(Project $project): ?\DateTimeInterface
    {
        $enteredArchive = Task::where('project_id', $project->id)
            ->where('department_id', $project->department_id)
            ->orderBy('id')
            ->value('created_at');

        if ($enteredArchive) {
            return $enteredArchive;
        }

        $leftLast = Task::where('project_id', $project->id)
            ->max('completed_at');

        return $leftLast ? \Illuminate\Support\Carbon::parse($leftLast) : null;
    }
}
