<?php

namespace App\Console\Commands;

use App\Models\Project;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Takes the projects whose finance option has "Show in Zones" = No (Cash, since
 * 2026-12-11) off the Zones board: zone cleared, pending zone follow-ups
 * resolved. Run by hand once after deploying the switch; the board already
 * hides them, this clears what they still carry so the project page drops its
 * Zones section too.
 *
 * Kept, and listed for a person to decide:
 *  - a project holding zone notes, files or dates - someone has worked it on
 *    the funding side, and clearing its zone would hide that work (the project
 *    page shows the Zones section only while the project has a zone). The
 *    board hides it all the same;
 *  - any project id passed with --except.
 *
 * Nothing is deleted: the zone history (`project_zone_movements`) stays, so
 * where each project was can still be read. Safe to run twice.
 */
class RemoveHiddenFinanceOptionsFromZones extends Command
{
    protected $signature = 'zones:remove-hidden-finance-options
        {--dry-run : List what would be removed without writing anything}
        {--except=* : Project id(s) to leave alone}';

    protected $description = 'Take projects whose finance option is not shown in Zones (Cash) off the Zones board.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $except = array_map('intval', (array) $this->option('except'));

        $shown = Project::query()->shownInZones()->select('projects.id');

        $projects = Project::query()
            ->with('zone:id,name')
            ->whereNotNull('zone_id')
            ->whereNotIn('id', $shown)
            ->when($except, fn ($query) => $query->whereNotIn('id', $except))
            ->orderBy('zone_id')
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
                '%-6s %-40s %s',
                $project->code,
                mb_strimwidth((string) $project->project_name, 0, 40),
                $project->zone?->name ?? '-'
            ));

            $removed++;

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use ($project) {
                // Query builder on purpose: no model event, so nothing else
                // reacts to the zone being cleared.
                DB::table('projects')->where('id', $project->id)->update([
                    'zone_id' => null,
                    'zone_entered_at' => null,
                ]);

                DB::table('project_follow_ups')
                    ->where('project_id', $project->id)
                    ->whereNotNull('zone_id')
                    ->where('status', 'Pending')
                    ->update(['status' => 'Resolved', 'resolved_date' => now()]);

                activity()
                    ->performedOn($project)
                    ->withProperties(['from_zone_id' => $project->zone_id])
                    ->log('Taken off the Zones board: its finance option is not shown in Zones.');
            });
        }

        foreach ($kept as $project) {
            $this->warn(sprintf(
                'Kept %s %s (%s): it has zone notes, files or dates. Hidden from the board, zone left in place.',
                $project->code,
                $project->project_name,
                $project->zone?->name ?? '-'
            ));
        }

        $this->info(sprintf(
            '%s %d project(s) from Zones; kept %d.',
            $dryRun ? 'Would remove' : 'Removed',
            $removed,
            count($kept)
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
