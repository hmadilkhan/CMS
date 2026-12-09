<?php

namespace App\Console\Commands;

use App\Models\Project;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One-off cleanup for the 2026-12-03 entry change: a project now enters Zones
 * only once Engineering is complete (Engineering -> Permitting). Projects the
 * old rules put on the board early (Deal Review -> Pre NTP, Site Survey -> NTP)
 * and that have never been past Engineering are taken off it - zone cleared,
 * their zone history and zone activity-log entries deleted, at the client's
 * request. They come back on their own at Pre NTP when they reach Permitting.
 *
 * Never touched:
 *  - a project that has ever been in Permitting or beyond (a task in any of
 *    those departments): once on the board, it stays, wherever it went after;
 *  - a project holding zone notes, files or dates - someone has worked it on
 *    the funding side, so it is listed and left for a person to decide;
 *  - any project id passed with --except.
 *
 * Safe to run twice: the second run finds nothing left to remove.
 *
 * DO NOT RUN IT AGAIN (since 2026-12-09). The entry rule changed once more: a
 * project now enters Pre NTP on ARRIVING in Engineering, so this would take
 * those projects back off the board. Its departments are fixed below rather
 * than read from `zones.entry`, which no longer describes the 2026-12-03 rule.
 */
class RemoveProjectsBeforeEngineeringFromZones extends Command
{
    /** The 2026-12-03 entry move this cleanup was written for. */
    private const ENGINEERING = 3;

    private const PERMITTING = 4;

    protected $signature = 'zones:remove-before-engineering
        {--dry-run : List what would be removed without writing anything}
        {--except=* : Project id(s) to leave on the board}';

    protected $description = 'One-off of 2026-12-03, superseded on 2026-12-09 - do not run: takes projects not yet past Engineering off the Zones board.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $except = array_map('intval', (array) $this->option('except'));

        $before = range(1, self::ENGINEERING);
        $skip = array_map('intval', (array) config('zones.backfill.skip_departments', []));

        $projects = Project::query()
            ->with('zone:id,name')
            ->whereNotNull('zone_id')
            ->whereIn('department_id', $before)
            ->when($except, fn ($query) => $query->whereNotIn('id', $except))
            ->whereNotExists(function (Builder $query) use ($skip) {
                $query->select(DB::raw(1))
                    ->from('tasks')
                    ->whereColumn('tasks.project_id', 'projects.id')
                    ->where('tasks.department_id', '>=', self::PERMITTING)
                    ->when($skip, fn ($inner) => $inner->whereNotIn('tasks.department_id', $skip));
            })
            ->orderBy('department_id')
            ->orderBy('id')
            ->get();

        $removed = 0;
        $kept = [];

        foreach ($projects as $project) {
            if ($this->hasZoneWork($project->id)) {
                $kept[] = $project;

                continue;
            }

            $this->line(sprintf(
                '%-6s %-40s dept %d  %s',
                $project->code,
                mb_strimwidth((string) $project->project_name, 0, 40),
                $project->department_id,
                $project->zone?->name ?? '-'
            ));

            $removed++;

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use ($project) {
                DB::table('project_zone_movements')->where('project_id', $project->id)->delete();

                DB::table('activity_log')
                    ->where('subject_type', Project::class)
                    ->where('subject_id', $project->id)
                    ->whereNotNull('properties->to_zone_id')
                    ->delete();

                // Query builder on purpose: no model event, no new log entry.
                DB::table('projects')->where('id', $project->id)->update([
                    'zone_id' => null,
                    'zone_entered_at' => null,
                ]);
            });
        }

        foreach ($kept as $project) {
            $this->warn(sprintf(
                'Kept %s %s: it has zone notes, files or dates.',
                $project->code,
                $project->project_name
            ));
        }

        $this->info(sprintf(
            '%s %d project(s) from Zones.',
            $dryRun ? 'Would remove' : 'Removed',
            $removed
        ));

        return self::SUCCESS;
    }

    private function hasZoneWork(int $projectId): bool
    {
        return DB::table('project_zone_notes')->where('project_id', $projectId)->exists()
            || DB::table('project_zone_files')->where('project_id', $projectId)->exists()
            || DB::table('project_zone_dates')->where('project_id', $projectId)->exists();
    }
}
