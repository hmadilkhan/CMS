<div>
    @php
        $showEditFields =
            (($ghost == 'ghost' && $departmentId == 7) || ($ghost != 'ghost' && $departmentId == $projectDepartmentId))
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
