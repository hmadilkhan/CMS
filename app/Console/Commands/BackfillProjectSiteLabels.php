<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\ProjectSiteLabelService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives existing projects their Site Label, in two passes:
 *
 * 1. Names that carry a label typed by hand, before Site Label existed:
 *    last name "Guan - 61st Ave" or "Johnson (5475)", first name "Nathan - SB9".
 *    The customer gets the plain name back (Guan, Johnson, Nathan) and the
 *    project the label (61st Ave, 5475, SB9). Only " - " with spaces counts, so
 *    a hyphenated surname ("Hui-Yang") is left alone.
 * 2. Live projects that still share a first + last name with another: each one
 *    without a label gets its street ("Oak Street"), as a new same-name project
 *    would give it. Where two would get the same street, the later one keeps no
 *    label and is listed - a person has to choose one (e.g. "2nd Deal").
 *
 * Live projects only, a project that already has a label is never changed, and
 * it is safe to run again. Run with --dry-run first and have the list approved:
 * pass 1 changes customer names.
 */
class BackfillProjectSiteLabels extends Command
{
    protected $signature = 'projects:site-labels {--dry-run : List what would change without writing}';

    protected $description = 'Give existing same-name projects a Site Label, and move hand-typed labels out of customer names';

    public function handle(ProjectSiteLabelService $labels): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $projects = Project::with('customer')->whereHas('customer')->orderBy('id')->get();
        $changes = [];
        $unresolved = [];

        // Pass 1: labels typed into the customer's name.
        foreach ($projects as $project) {
            if (filled($project->site_label)) {
                continue;
            }

            $customer = $project->customer;
            [$first, $last, $label] = $this->splitName((string) $customer->first_name, (string) $customer->last_name);

            if ($label === null) {
                continue;
            }

            $changes[$project->id] = [
                'from' => $customer->first_name.' / '.$customer->last_name,
                'first' => $first,
                'last' => $last,
                'label' => $label,
                'why' => 'label typed into the name',
            ];
            // In memory only, so pass 2 groups by the corrected names.
            $customer->first_name = $first;
            $customer->last_name = $last;
            $project->site_label = $label;
        }

        // Pass 2: same-name groups.
        $groups = $projects->groupBy(fn (Project $p) => ProjectSiteLabelService::nameKey($p->customer->first_name, $p->customer->last_name))
            ->filter(fn ($group, $key) => $key !== '' && $group->count() > 1);

        foreach ($groups as $group) {
            foreach ($labels->plannedLabels($group) as $projectId => $label) {
                $project = $group->firstWhere('id', $projectId);

                if (filled($project->site_label)) {
                    continue;
                }

                if ($label === null) {
                    $unresolved[] = [$project->code, $project->customer->first_name.' '.$project->customer->last_name, $project->customer->street];

                    continue;
                }

                $changes[$project->id] = [
                    'from' => $project->customer->first_name.' / '.$project->customer->last_name,
                    'first' => $project->customer->first_name,
                    'last' => $project->customer->last_name,
                    'label' => $label,
                    'why' => 'same name as another project',
                ];
                $project->site_label = $label;
            }
        }

        $rows = [];
        foreach ($changes as $projectId => $change) {
            $project = $projects->firstWhere('id', $projectId);
            $rows[] = [
                $project->code,
                $project->getOriginal('project_name'),
                ProjectSiteLabelService::projectName($change['first'], $change['last'], $change['label']),
                $change['from'] !== $change['first'].' / '.$change['last'] ? $change['from'].' -> '.$change['first'].' / '.$change['last'] : '(unchanged)',
                $change['why'],
            ];
        }

        if ($rows) {
            $this->table(['Code', 'Project name now', 'Project name after', 'Customer first / last name', 'Why'], $rows);
        }

        if (! $dryRun && $changes) {
            DB::transaction(function () use ($changes, $projects) {
                foreach ($changes as $projectId => $change) {
                    $project = $projects->firstWhere('id', $projectId);
                    $project->customer->forceFill(['first_name' => $change['first'], 'last_name' => $change['last']])->save();
                    $project->forceFill([
                        'site_label' => $change['label'],
                        'project_name' => ProjectSiteLabelService::projectName($change['first'], $change['last'], $change['label']),
                    ])->save();
                }
            });
        }

        $this->info(($dryRun ? 'Would label ' : 'Labelled ').count($changes).' project(s).');

        if ($unresolved) {
            $this->warn(count($unresolved).' project(s) share a name AND a street with another, so no label could be chosen for them. Give each one by hand on the customer form (e.g. "2nd Deal"):');
            $this->table(['Code', 'Name', 'Street'], $unresolved);
        }

        return self::SUCCESS;
    }

    /**
     * [first, last, label|null]: "Guan - 61st Ave" -> [.., Guan, 61st Ave],
     * "Johnson (5475)" -> [.., Johnson, 5475], first "Nathan - SB9" -> [Nathan, .., SB9].
     */
    private function splitName(string $first, string $last): array
    {
        $clip = fn (string $label) => mb_substr(trim($label), 0, ProjectSiteLabelService::MAX_LENGTH);

        if (preg_match('/^(.+?)\s+-\s+(.+)$/u', trim($last), $m)) {
            return [$first, trim($m[1]), $clip($m[2])];
        }
        if (preg_match('/^(.+?)\s*\(([^()]+)\)$/u', trim($last), $m)) {
            return [$first, trim($m[1]), $clip($m[2])];
        }
        if (preg_match('/^(.+?)\s+-\s+(.+)$/u', trim($first), $m)) {
            return [trim($m[1]), $last, $clip($m[2])];
        }

        return [$first, $last, null];
    }
}
