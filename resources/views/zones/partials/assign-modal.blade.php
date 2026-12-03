{{-- ZONE ASSIGN MODAL - the funding side's own assignment (docs/zones.md §6).
     Assigns the project to a Funding Manager with the note its zone card shows,
     and optionally a follow-up for the assignee's dashboard. It never touches
     the department task, so Operations' "Assigned:" and card note stay put.
     Styled like the department "Assign Notes" modal. --}}
@php
    $zoneAssignCandidates = app(\App\Services\ZoneAssignmentService::class)->candidates();
    $currentZoneAssignment = $project->zoneAssignment;
@endphp
<div class="modal fade" id="zoneAssignModal" tabindex="-1" aria-labelledby="zoneAssignModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content"
            style="border-radius: 20px; border: none; box-shadow: 0 10px 40px rgba(0,0,0,0.2);">
            <div class="modal-header"
                style="background: var(--solen-gradient); border-radius: 20px 20px 0 0; padding: 1.5rem; border: none;">
                <h5 class="modal-title fw-bold text-white" id="zoneAssignModalLabel">
                    <i class="icofont-users-alt-4 me-2"></i>Zone Assignment
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                    aria-label="Close"></button>
            </div>
            <form id="zoneAssignForm">
                <div class="modal-body" style="padding: 2rem;">
                    <p class="small text-muted mb-4">
                        Only the Zones side sees this. The project's assignment and card note in
                        Operations do not change.
                    </p>
                    <div class="row">
                        <div class="col-sm-12 mb-3">
                            <label for="zoneAssignEmployee" class="form-label fw-bold" style="color: var(--solen-warm-text);">
                                <i class="icofont-user-alt-3 me-2"></i>Funding Manager
                            </label>
                            <select class="form-select" id="zoneAssignEmployee" name="employee_id" required
                                style="border-radius: 12px; border: 2px solid var(--solen-primary-border-strong); padding: 0.75rem; color: var(--solen-warm-text);">
                                <option value="">Select a Funding Manager</option>
                                @foreach ($zoneAssignCandidates as $candidate)
                                    <option value="{{ $candidate->id }}"
                                        @selected(optional($currentZoneAssignment)->employee_id == $candidate->id)>
                                        {{ $candidate->name }}
                                    </option>
                                @endforeach
                            </select>
                            @if ($zoneAssignCandidates->isEmpty())
                                <small class="text-danger">No Funding Manager has an employee record yet.</small>
                            @endif
                        </div>

                        <div class="col-sm-12 mb-3">
                            <label for="zoneAssignNote" class="form-label fw-bold" style="color: var(--solen-warm-text);">
                                <i class="icofont-pencil-alt-2 me-2"></i>Card Note
                            </label>
                            <textarea class="form-control" id="zoneAssignNote" name="note" rows="4" maxlength="2000"
                                style="border-radius: 12px; border: 2px solid var(--solen-primary-border-strong); padding: 1rem; background-color: #ffffff; color: var(--solen-warm-text);"
                                placeholder="Shown on this project's card on the Zones board...">{{ optional($currentZoneAssignment)->note }}</textarea>
                        </div>

                        <div class="col-sm-12 mb-3">
                            <div class="form-check" style="padding-left: 2rem;">
                                <input class="form-check-input" type="checkbox" id="zoneFollowUpCheckbox"
                                    name="follow_up" value="1"
                                    style="width: 20px; height: 20px; cursor: pointer; border-radius: 6px;">
                                <label class="form-check-label fw-bold" for="zoneFollowUpCheckbox"
                                    style="color: var(--solen-warm-text); margin-left: 0.5rem; cursor: pointer;">
                                    <i class="icofont-calendar me-2"></i>Set Follow-up Date
                                </label>
                            </div>
                        </div>

                        <div class="col-sm-12 mb-3" id="zoneFollowUpDateContainer" style="display: none;">
                            <label for="zoneFollowUpDate" class="form-label fw-bold" style="color: var(--solen-warm-text);">
                                <i class="icofont-clock-time me-2"></i>Follow-up Date
                            </label>
                            <input type="date" class="form-control" id="zoneFollowUpDate" name="follow_up_date"
                                style="border-radius: 12px; border: 2px solid var(--solen-primary-border-strong); padding: 0.75rem; background-color: #ffffff; color: var(--solen-warm-text);">
                            <small class="text-muted">Appears on the assignee's dashboard under Follow Up Tasks.</small>
                        </div>

                        <div class="col-sm-12 mb-2">
                            <div class="small mb-2" id="zoneAssignFeedback"></div>
                            <button type="submit" class="btn w-100" id="zoneAssignSubmit"
                                style="background: var(--solen-gradient); color: white; border: none; padding: 0.75rem 1.5rem; border-radius: 12px; font-weight: 600; box-shadow: 0 4px 15px var(--solen-primary-shadow);">
                                <i class="icofont-save me-2"></i>Save Assignment
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    (function () {
        const form = document.getElementById('zoneAssignForm');
        const checkbox = document.getElementById('zoneFollowUpCheckbox');
        const dateBox = document.getElementById('zoneFollowUpDateContainer');
        const dateInput = document.getElementById('zoneFollowUpDate');
        const feedback = document.getElementById('zoneAssignFeedback');
        const button = document.getElementById('zoneAssignSubmit');

        if (!form) {
            return;
        }

        checkbox.addEventListener('change', function () {
            dateBox.style.display = checkbox.checked ? '' : 'none';
            dateInput.required = checkbox.checked;
            if (!checkbox.checked) {
                dateInput.value = '';
            }
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (button.disabled) {
                return;
            }

            const payload = {
                project_id: {{ (int) $project->id }},
                employee_id: document.getElementById('zoneAssignEmployee').value,
                note: document.getElementById('zoneAssignNote').value,
                follow_up: checkbox.checked ? 1 : 0,
                follow_up_date: checkbox.checked ? dateInput.value : null
            };

            button.disabled = true;
            feedback.textContent = '';
            feedback.className = 'small mb-2';

            fetch('{{ route('zones.assign') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json'
                },
                body: JSON.stringify(payload)
            })
                .then(function (response) {
                    return response.json().then(function (data) {
                        return { ok: response.ok, data: data };
                    });
                })
                .then(function (result) {
                    if (result.ok) {
                        feedback.textContent = result.data.message || 'Saved.';
                        feedback.className = 'small mb-2 text-success';
                        {{-- The status bar is server-rendered, like the rest of the
                             Zones section, so reload to show the new assignee. --}}
                        window.setTimeout(function () {
                            window.location.reload();
                        }, 700);
                        return;
                    }

                    button.disabled = false;
                    const errors = result.data.errors ? Object.values(result.data.errors).flat() : [];
                    feedback.textContent = errors[0] || result.data.message || 'The assignment could not be saved.';
                    feedback.className = 'small mb-2 text-danger';
                })
                .catch(function () {
                    button.disabled = false;
                    feedback.textContent = 'The assignment could not be saved. Please try again.';
                    feedback.className = 'small mb-2 text-danger';
                });
        });
    })();
</script>
