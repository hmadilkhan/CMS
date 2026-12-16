<div>
    {{-- Editable: the department the project is in, and the PTO tab while the
         project is on the Pre-Inspection lane (its MSA request) - however the
         page was opened. See Project::opensPtoFormFor(). --}}
    @php
        $showEditFields =
            ($departmentId == $projectDepartmentId
                || ($departmentId == 7 && \App\Models\Project::opensPtoFormFor($project, $ghost)))
            && !auth()->user()?->isZoneOnlyUser();
    @endphp
    {{-- A Funding-Manager-only user reads every department's fields, never edits them. --}}
    @if ($showEditFields && ($viewSource != 'website'))
        @livewire('project.project-fields.edit-fields', ['project' => $project, 'departmentId' => $departmentId, 'ghost' => $ghost])
    @else
        @livewire('project.project-fields.view-fields', ['project' => $project, 'departmentId' => $departmentId])
    @endif
    {{-- @if ($departmentId == $projectDepartmentId)
        @livewire('project.project-fields.edit-fields', ['project' => $project, 'departmentId' => $departmentId, 'ghost' => $ghost])
    @else
        @livewire('project.project-fields.view-fields', ['project' => $project, 'departmentId' => $departmentId])
    @endif --}}
</div>
