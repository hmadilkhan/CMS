<?php

namespace App\Livewire\Concerns;

use App\Models\Project;
use App\Models\Task;
use App\Services\MentionLaneEditService;
use Illuminate\Support\Carbon;

/**
 * Who may ADD a note or upload a file in a department tab of the project page.
 *
 * The tab of the department the project is in (or Pre-Inspection on a ghost
 * page) always could. A user who was @mentioned on the project and opened the
 * mention's link may also add to their OWN department's tab until the link
 * expires (MentionLaneEditService).
 *
 * The page hides the controls for every other tab, but that was only a view
 * rule: a Livewire request carries departmentId from the browser. These
 * checks run on the server too. Zone tabs keep their own rule and are not
 * handled here. Editing or deleting one's own existing note is unchanged.
 */
trait ChecksLaneEditAccess
{
    /** When the current user's mention access to this tab ends, or null. */
    protected function mentionEditUntil(): ?Carbon
    {
        if (! empty($this->zoneId) || $this->onPublicWebsiteView() || ! auth()->check()) {
            return null;
        }

        return app(MentionLaneEditService::class)
            ->editableUntil(auth()->user(), $this->projectId, $this->departmentId);
    }

    /**
     * Why the current user may add to this tab: 'lane' (the project is in it),
     * 'mention' (lent by a mention link), or null when they may not.
     */
    protected function laneAddAccess(): ?string
    {
        if (! empty($this->zoneId)) {
            return 'lane';
        }

        $project = Project::select('id', 'department_id')->find($this->projectId);

        if (! $project) {
            return null;
        }

        $departmentId = (int) $this->departmentId;

        if ($departmentId === (int) $project->department_id
            || ($this->ghost === 'ghost' && $departmentId === 7)) {
            return 'lane';
        }

        return $this->mentionEditUntil() ? 'mention' : null;
    }

    /**
     * The task a note or file added through a mention belongs to: that
     * department's own latest stint, not the stint the project is in now.
     */
    protected function mentionLaneTaskId()
    {
        return Task::where('project_id', $this->projectId)
            ->where('department_id', $this->departmentId)
            ->max('id') ?? $this->taskId;
    }

    protected function laneClosedMessage(): string
    {
        return 'This lane is read-only now: the project is no longer in it, or your edit access from a mention has ended. Reload the page.';
    }
}
