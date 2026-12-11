<?php

namespace App\Livewire\Project\ProjectFields;

use App\Models\Project;
use Livewire\Component;

class ViewFields extends Component
{
    /**
     * Where the Monitoring Link box lives: Installation, and Activation (which
     * needs it to archive the project). Ids, like the rest of these views.
     */
    public const MONITORING_LINK_DEPARTMENTS = [5, 10];

    public $project;

    public $departmentId;

    /** The Funding Manager's Monitoring Link entry (see canEnterMonitoringLink). */
    public $monitoringLink = '';

    public $monitoringLinkSaved = false;

    /**
     * The one field a Funding Manager may fill in on these otherwise read-only
     * fields: the Monitoring Link, on the tab of the department the project is
     * in now (Installation or Activation), and only while it is still empty. A
     * link already on file is corrected by moving the project back to
     * Installation, as for everyone else.
     */
    public function canEnterMonitoringLink(): bool
    {
        $user = auth()->user();

        return $user !== null
            && $user->isFundingManager()
            && in_array((int) $this->departmentId, self::MONITORING_LINK_DEPARTMENTS, true)
            && (int) $this->project->department_id === (int) $this->departmentId
            && trim((string) $this->project->monitoring_link) === '';
    }

    public function saveMonitoringLink(): void
    {
        // Read the project as it is now: it may have moved, or someone may have
        // filled the link, since this page was opened.
        $this->project->refresh();
        abort_unless($this->canEnterMonitoringLink(), 403);

        $this->monitoringLink = trim((string) $this->monitoringLink);
        $this->validate(
            ['monitoringLink' => 'required|string|max:255'],
            ['monitoringLink.required' => 'Enter the Monitoring Link.'],
        );

        // Only this column, whatever else the request carries.
        Project::whereKey($this->project->id)->update(['monitoring_link' => $this->monitoringLink]);
        $this->project->refresh();

        $user = auth()->user();
        activity('project')
            ->performedOn($this->project)
            ->causedBy($user)
            ->withProperties(['monitoring_link' => $this->monitoringLink])
            ->setEvent('updated')
            ->log("{$user->name} updated the project fields: monitoring_link.");

        $this->monitoringLinkSaved = true;

        // The header's "Monitoring Site" button follows the saved link.
        $this->dispatch('monitoring-link-updated', url: $this->project->monitoring_url);
    }

    public function render()
    {
        return view('livewire.project.project-fields.view-fields', [
            'canEnterMonitoringLink' => $this->canEnterMonitoringLink(),
        ]);
    }
}
