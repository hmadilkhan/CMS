<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Models\Project;
use App\Models\SubDepartment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retires the New Construction lanes (client, 2026-12-14): New Construction is
 * a flag on the project now (projects.is_adu, shown as a symbol on the card),
 * not a lane in every department.
 *
 * For each department's New Construction lane:
 *  - every project in it moves to that department's first open lane
 *    (SubDepartment::firstOpenLane: active, open to moves, lowest order, so
 *    Installation -> Install Not Scheduled, never the closed Install Pending
 *    Document), and so does the task it is sitting in now (its latest task,
 *    only while that task is in the lane). Older task rows are its history and
 *    are left alone;
 *  - each move is written to the project's activity log;
 *  - the lane is then switched off (is_active = 0) - never deleted, so the
 *    Department Logs of past stints keep its name.
 *
 * The New Construction flag is NOT changed: a project in the lane without the
 * flag is moved like the rest and listed, for a person to decide.
 *
 * Writes through the query builder, so no model event (date notifiers, zone
 * hooks) reacts. Soft-deleted projects move too, so a restored one never lands
 * in a switched-off lane. Safe to run twice: a second run finds nothing to move.
 */
class RetireNewConstructionLanes extends Command
{
    protected $signature = 'projects:retire-new-construction-lanes
        {--dry-run : List what would move without writing anything}';

    protected $description = 'Move projects out of the New Construction lanes into each department\'s first open lane, then switch those lanes off.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $lanes = SubDepartment::query()
            ->where('name', SubDepartment::NEW_CONSTRUCTION)
            ->orderBy('department_id')
            ->get();

        if ($lanes->isEmpty()) {
            $this->info('No New Construction lanes found. Nothing to do.');

            return self::SUCCESS;
        }

        // Work out every target before writing anything: a department with no
        // open lane stops the whole run rather than leaving it half done.
        $plan = [];

        foreach ($lanes as $lane) {
            $target = SubDepartment::firstOpenLane((int) $lane->department_id);
            $department = Department::withTrashed()->find($lane->department_id);

            if (! $target) {
                $this->error(sprintf(
                    'Department %s (#%d) has no open lane to move its New Construction projects to. Nothing was changed.',
                    $department->name ?? '?',
                    $lane->department_id
                ));

                return self::FAILURE;
            }

            $plan[] = [$lane, $target, $department];
        }

        $moved = 0;
        $withoutFlag = [];

        foreach ($plan as [$lane, $target, $department]) {
            $projects = Project::withTrashed()
                ->where('sub_department_id', $lane->id)
                ->orderBy('id')
                ->get();

            $this->line(sprintf(
                '%s: New Construction (#%d) -> %s (#%d): %d project(s)%s',
                $department->name ?? '?',
                $lane->id,
                $target->name,
                $target->id,
                $projects->count(),
                $lane->is_active ? '' : ' [lane already switched off]'
            ));

            foreach ($projects as $project) {
                $this->line(sprintf(
                    '    #%-6s %-40s flag: %s%s',
                    $project->code,
                    mb_strimwidth((string) $project->project_name, 0, 40),
                    $project->is_adu ? 'New Construction' : 'NOT SET',
                    $project->trashed() ? ' (deleted)' : ''
                ));

                if (! $project->is_adu) {
                    $withoutFlag[] = $project;
                }
            }

            $moved += $projects->count();

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use ($lane, $target, $department, $projects) {
                foreach ($projects as $project) {
                    DB::table('projects')
                        ->where('id', $project->id)
                        ->update(['sub_department_id' => $target->id]);

                    $latestTaskId = DB::table('tasks')
                        ->where('project_id', $project->id)
                        ->max('id');

                    if ($latestTaskId) {
                        DB::table('tasks')
                            ->where('id', $latestTaskId)
                            ->where('sub_department_id', $lane->id)
                            ->update(['sub_department_id' => $target->id]);
                    }

                    activity('project')
                        ->performedOn($project)
                        ->setEvent('update')
                        ->withProperties([
                            'from_sub_department_id' => $lane->id,
                            'to_sub_department_id' => $target->id,
                        ])
                        ->log(sprintf(
                            'Moved from %s > New Construction to %s > %s: the New Construction lanes were retired (New Construction is now a flag on the project).',
                            $department->name ?? '?',
                            $department->name ?? '?',
                            $target->name
                        ));
                }

                DB::table('sub_departments')
                    ->where('id', $lane->id)
                    ->update(['is_active' => false, 'updated_at' => now()]);
            });
        }

        foreach ($withoutFlag as $project) {
            $this->warn(sprintf(
                '#%s %s was in a New Construction lane but its New Construction flag is not set. %s; the flag was left as it is.',
                $project->code,
                $project->project_name,
                $dryRun ? 'It would be moved' : 'Moved'
            ));
        }

        $this->info(sprintf(
            '%s %d project(s) and %s %d New Construction lane(s).',
            $dryRun ? 'Would move' : 'Moved',
            $moved,
            $dryRun ? 'would switch off' : 'switched off',
            count($plan)
        ));

        return self::SUCCESS;
    }
}
