{{-- The card's "Assigned To" row. For those who may assign (User::canAssignProjects)
     it opens the card popup instead of the project - see board-card-modal. --}}
<div class="info-row d-flex justify-content-between align-items-center {{ $canAssignCards ? 'board-assign-trigger' : '' }}"
    @if ($canAssignCards) data-board-assign role="button" tabindex="0"
        title="Change who it is assigned to, the card note or a follow-up" @endif>
    <span class="info-label"><i class="icofont-group-students me-2"></i>Assigned To</span>
    <span class="info-value text-truncate ms-2">
        {{ optional(optional($project->assignedPerson[0] ?? null)->employee)->name }}
        @if ($canAssignCards)
            <i class="icofont-pencil-alt-2 board-assign-pencil"></i>
        @endif
    </span>
</div>
