<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\Task;
use App\Services\ZoneService;
use Illuminate\Console\Command;

/**
 * The one-off that goes with the 2026-12-09 entry rule: a project now enters
 * Zones (at Pre NTP) on arriving in Engineering, instead of on leaving it. The
 * projects already sitting in Engineering made that arrival before the rule
 * existed, so they have no zone; the client asked for them to be put in Pre
 * NTP too.
 *
 * Like the other catch-ups it never touches a project that already has a zone,
 * raises no "Moved into" finance milestone, and writes an `is_auto` movement
 * row. Safe to run twice: the second run finds nothing left to place.
 */
class BackfillEngineeringProjectZones extends Command
{
    protected $signature = 'zones:backfill-engineering
        {--dry-run : Show what would be placed without writing anything}
        {--limit= : Stop after this many projects}';

    protected $description = 'Put projects sitting in Engineering, with no zone, into the Pre NTP zone.';

    public function handle(ZoneService $zones): int
    {
        $zone = $zones->zoneBySlug(config('zones.entry.zone', 'pre_ntp'));

        if (! $zone) {
            $this->error('There is no Pre NTP zone.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $query = Project::query()
            ->whereNull('zone_id')
            ->shownInZones()
            ->where('department_id', (int) config('zones.entry.department_id'))
            ->orderBy('id');

        if ($limit = $this->option('limit')) {
            $query->limit((int) $limit);
        }

        $placed = 0;

        foreach ($query->cursor() as $project) {
            $placed++;

            if ($dryRun) {
                $this->line(sprintf('  #%s %s', $project->code, $project->project_name));

                continue;
            }

            $zones->backfill(
                $project,
                $zone,
                $this->enteredEngineeringAt($project),
                'Placed in the Pre NTP zone: in Engineering.'
            );
        }

        $this->info(sprintf(
            '%s %d project(s) in Engineering into the %s zone.',
            $dryRun ? 'Would place' : 'Placed',
            $placed,
            $zone->name
        ));

        return self::SUCCESS;
    }

    /**
     * When the project reached Engineering this time round - the latest task
     * opened for it there - so the box's "in this zone" reads from the real
     * date. Null (now) when it has no such task.
     */
    private function enteredEngineeringAt(Project $project): ?\DateTimeInterface
    {
        return Task::where('project_id', $project->id)
            ->where('department_id', $project->department_id)
            ->latest('id')
            ->value('created_at');
    }
}
