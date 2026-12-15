{{-- Attributes on a projects-board card: what the card popup needs
     (projects/partial/board-card-modal). Written inside the card's <a> tag.
     $draggable: the card may be dragged to another lane of its department. --}}
data-board-card
data-project-id="{{ $project->id }}"
data-project-name="{{ $project->display_name }}"
data-task-id="{{ optional($project->assignedPerson[0] ?? null)->id }}"
data-department-id="{{ $project->department_id }}"
data-lane-id="{{ $project->sub_department_id }}"
data-lane-name="{{ optional($project->subdepartment)->name }}"
data-employee-id="{{ optional($project->assignedPerson[0] ?? null)->employee_id }}"
data-employee-name="{{ optional(optional($project->assignedPerson[0] ?? null)->employee)->name }}"
data-card-note="{{ optional($project->notes)->assign_to_notes }}"
@if ($draggable) draggable="true" title="Drag to another lane to move it" @endif
