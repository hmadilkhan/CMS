{{-- The Zones board's card popup - the projects board's popup for the funding
     side (projects/partial/board-card-modal), in the same two modes:

     - "move": a card was dragged to another column (NTP / M1 / M2). "Save &
       Move" sends the zone move and the zone assignment in ONE request
       (zones.move with `with_assignment`), so a refused assignment never moves
       the project. A zone move can raise finance milestones, which is why it
       always goes through this popup and never happens on the drop alone.
     - "save": the card's "Assigned To" row was clicked; "Save" goes to
       zones.assign, exactly like the project page's Zone Assignment popup.

     Moving FORWARD needs the zone being left to have its tab fields filled
     (ZoneService::fieldsNeededToMove, client 2026-12-15). On drop the popup
     asks zones.move-fields and shows the empty ones as inputs; they are saved
     with the move. Moving back, or to the archive, asks nothing.

     The assignment is the funding side's own (project_zone_assignments): it
     never touches the department task, so Operations' assignee and card note
     stay put. Cards are re-rendered by ajax, so every handler is delegated. --}}
@php
    $zoneCardCandidates = app(\App\Services\ZoneAssignmentService::class)->candidates();
@endphp
<style>
    [data-zone-card][draggable="true"] {
        cursor: grab;
    }

    .zone-card-dragging {
        opacity: 0.45;
    }

    .zone-lane-target {
        outline: 2px dashed var(--solen-primary-border-stronger);
        outline-offset: -2px;
    }

    .zone-lane-over {
        outline-color: var(--solen-primary);
        background: rgba(240, 122, 36, 0.08) !important;
    }

    .zone-assign-trigger {
        cursor: pointer;
    }

    .zone-assign-trigger:hover .info-value,
    .zone-assign-trigger:focus .info-value {
        text-decoration: underline;
    }

    .zone-assign-pencil {
        font-size: 0.8em;
        margin-left: 0.25rem;
        opacity: 0;
        transition: opacity 0.15s;
    }

    .zone-assign-trigger:hover .zone-assign-pencil,
    .zone-assign-trigger:focus .zone-assign-pencil {
        opacity: 0.8;
    }

    #zoneCardModal .form-control,
    #zoneCardModal .form-select {
        border-radius: 12px;
        border: 2px solid var(--solen-primary-border-strong);
        color: var(--solen-warm-text);
    }

    #zoneCardModal .zone-card-fields {
        border: 1px solid var(--solen-primary-border-stronger);
        border-radius: 12px;
        padding: 0.75rem 1rem;
        background: #fffaf6;
    }

    #zoneCardModal .zone-card-move-line {
        background: var(--solen-primary-soft);
        border-radius: 10px;
        padding: 0.6rem 0.9rem;
        color: var(--solen-warm-text);
        font-weight: 600;
    }
</style>

<div class="modal fade" id="zoneCardModal" tabindex="-1" aria-labelledby="zoneCardModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content" style="border-radius: 20px; border: none; box-shadow: 0 10px 40px rgba(0,0,0,0.2);">
            <div class="modal-header"
                style="background: var(--solen-gradient); border-radius: 20px 20px 0 0; padding: 1.25rem 1.5rem; border: none;">
                <h5 class="modal-title fw-bold text-white" id="zoneCardModalLabel"></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="zoneCardForm">
                <div class="modal-body" style="padding: 1.5rem 2rem;">
                    <p class="mb-3">
                        <span class="text-muted d-block small">Project</span>
                        <span class="fw-bold" id="zoneCardProject"></span>
                    </p>

                    <div id="zoneCardMoveSection">
                        <div class="zone-card-move-line mb-3">
                            <i class="icofont-exchange me-2"></i><span id="zoneCardFrom"></span>
                            <i class="icofont-long-arrow-right mx-2"></i><span id="zoneCardTo"></span>
                        </div>
                        {{-- The zone being left must have its fields filled to move on
                             (ZoneService::fieldsNeededToMove); the empty ones are asked here. --}}
                        <div id="zoneCardFieldsSection" class="zone-card-fields mb-3 d-none">
                            <div class="fw-bold mb-1"><i class="icofont-ui-edit me-2"></i><span id="zoneCardFieldsTitle"></span></div>
                            <div class="small text-muted mb-2">These are empty, and the project cannot move on until they are filled in.</div>
                            <div id="zoneCardFields" class="row g-2"></div>
                        </div>
                        <div id="zoneCardFieldsLoading" class="small text-muted mb-3 d-none">
                            <i class="icofont-spinner icofont-spin me-1"></i>Checking the zone's fields...
                        </div>
                        <div class="mb-3">
                            <label for="zoneCardReason" class="form-label fw-bold">Move Reason
                                <span class="text-muted fw-normal">(optional - kept in the zone history, not on the card)</span></label>
                            <textarea id="zoneCardReason" class="form-control" rows="2"
                                placeholder="Why is it moving?"></textarea>
                        </div>
                        <hr>
                    </div>

                    <p class="small text-muted mb-3">
                        Only the Zones side sees this. The project's assignment and card note in
                        Operations do not change.
                    </p>

                    <div class="mb-3">
                        <label for="zoneCardEmployee" class="form-label fw-bold">
                            <i class="icofont-user-alt-3 me-2"></i>Funding Manager
                        </label>
                        <select id="zoneCardEmployee" class="form-select">
                            <option value="">Not assigned</option>
                            @foreach ($zoneCardCandidates as $candidate)
                                <option value="{{ $candidate->id }}">{{ $candidate->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="zoneCardNote" class="form-label fw-bold">
                            <i class="icofont-ui-note me-2"></i>Card Note
                        </label>
                        <textarea id="zoneCardNote" class="form-control" rows="3"
                            placeholder="The note shown at the bottom of the zone card"></textarea>
                    </div>

                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="zoneCardFollowUp">
                        <label class="form-check-label fw-bold" for="zoneCardFollowUp">
                            <i class="icofont-calendar me-2"></i>Set Follow-up Date
                        </label>
                    </div>

                    <div id="zoneCardFollowUpFields" class="d-none">
                        <div class="mb-3">
                            <label for="zoneCardFollowUpDate" class="form-label fw-bold">Follow-up Date</label>
                            <input type="date" class="form-control" id="zoneCardFollowUpDate">
                        </div>
                        <div class="mb-1">
                            <label for="zoneCardFollowUpNote" class="form-label fw-bold">Follow-up Note
                                <span class="text-muted fw-normal">(optional - the card note is used when empty)</span></label>
                            <textarea id="zoneCardFollowUpNote" class="form-control" rows="2"></textarea>
                        </div>
                    </div>

                    <div id="zoneCardError" class="alert alert-danger mt-3 mb-0 d-none"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="zoneCardSubmit"></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    {{-- Bootstrap's bundle is loaded at the end of the layout, so wait for it. --}}
    document.addEventListener('DOMContentLoaded', function () {
        const modalElement = document.getElementById('zoneCardModal');

        if (!modalElement) {
            return;
        }

        const modal = new bootstrap.Modal(modalElement);
        const el = function (id) { return document.getElementById(id); };
        const form = el('zoneCardForm');
        const employeeSelect = el('zoneCardEmployee');
        const noteInput = el('zoneCardNote');
        const reasonInput = el('zoneCardReason');
        const followUpBox = el('zoneCardFollowUp');
        const followUpFields = el('zoneCardFollowUpFields');
        const followUpDate = el('zoneCardFollowUpDate');
        const followUpNote = el('zoneCardFollowUpNote');
        const errorBox = el('zoneCardError');
        const submitButton = el('zoneCardSubmit');

        // Mouse only: on a phone the finger is scrolling the column.
        const canDrag = window.matchMedia('(pointer: fine)').matches;

        let dragged = null;
        let state = null;
        const fieldsSection = el('zoneCardFieldsSection');
        const fieldsBox = el('zoneCardFields');
        const fieldsLoading = el('zoneCardFieldsLoading');

        /* The leaving zone's empty fields, as inputs in the popup. */
        function renderFields(fields, fromZone) {
            fieldsBox.innerHTML = '';
            fieldsSection.classList.toggle('d-none', !fields.length);
            el('zoneCardFieldsTitle').textContent = 'Fill in ' + (fromZone || 'this zone') + ' fields';

            fields.forEach(function (field) {
                const col = document.createElement('div');
                col.className = 'col-md-6';
                const id = 'zoneCardField_' + field.input;
                const label = document.createElement('label');
                label.className = 'form-label fw-bold small mb-1';
                label.setAttribute('for', id);
                label.textContent = field.label;
                const input = document.createElement('input');
                input.type = field.type === 'date' ? 'date' : 'text';
                input.className = 'form-control';
                input.id = id;
                input.required = true;
                input.dataset.fieldInput = field.input;
                col.appendChild(label);
                col.appendChild(input);
                fieldsBox.appendChild(col);
            });
        }

        function fieldValues() {
            const values = {};
            fieldsBox.querySelectorAll('[data-field-input]').forEach(function (input) {
                values[input.dataset.fieldInput] = input.value;
            });
            return values;
        }

        function loadFields(card, lane) {
            renderFields([], '');
            fieldsLoading.classList.remove('d-none');
            submitButton.disabled = true;

            const query = new URLSearchParams({ project_id: card.projectId, zone_id: lane.id });

            fetch('{{ route('zones.move-fields') }}?' + query.toString(), { headers: { 'Accept': 'application/json' } })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    // A popup opened since for another card is not this one's.
                    if (!state || state.card !== card) {
                        return;
                    }
                    renderFields(data.fields || [], card.zoneName);
                })
                .catch(function () {
                    // The server checks again on Save & Move and names what is missing.
                })
                .then(function () {
                    if (state && state.card === card) {
                        fieldsLoading.classList.add('d-none');
                        submitButton.disabled = false;
                    }
                });
        }

        function clearLaneMarks() {
            document.querySelectorAll('.zone-lane-target, .zone-lane-over').forEach(function (lane) {
                lane.classList.remove('zone-lane-target', 'zone-lane-over');
            });
        }

        function acceptsDrop(lane) {
            return dragged
                && lane
                && lane.dataset.droppable === '1'
                && lane.dataset.zoneId !== dragged.zoneId;
        }

        /* -------------------------------------------------------------- drag */
        document.addEventListener('dragstart', function (event) {
            const card = event.target.closest && event.target.closest('[data-zone-card][draggable="true"]');

            if (!card) {
                return;
            }

            if (!canDrag) {
                event.preventDefault();
                return;
            }

            dragged = Object.assign({}, card.dataset);
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', card.dataset.projectId);
            card.classList.add('zone-card-dragging');

            document.querySelectorAll('[data-zone-lane]').forEach(function (lane) {
                if (acceptsDrop(lane)) {
                    lane.classList.add('zone-lane-target');
                }
            });
        });

        document.addEventListener('dragend', function () {
            document.querySelectorAll('.zone-card-dragging').forEach(function (card) {
                card.classList.remove('zone-card-dragging');
            });
            clearLaneMarks();
            dragged = null;
        });

        document.addEventListener('dragover', function (event) {
            const lane = event.target.closest && event.target.closest('[data-zone-lane]');

            if (!acceptsDrop(lane)) {
                return;
            }

            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            document.querySelectorAll('.zone-lane-over').forEach(function (other) {
                if (other !== lane) {
                    other.classList.remove('zone-lane-over');
                }
            });
            lane.classList.add('zone-lane-over');
        });

        document.addEventListener('drop', function (event) {
            const lane = event.target.closest && event.target.closest('[data-zone-lane]');

            if (!acceptsDrop(lane)) {
                return;
            }

            event.preventDefault();
            open('move', dragged, { id: lane.dataset.zoneId, name: lane.dataset.zoneName });
        });

        /* ------------------------------------------------ Assigned To click */
        function openFromRow(event) {
            const row = event.target.closest && event.target.closest('[data-zone-assign]');
            const card = row && row.closest('[data-zone-card]');

            if (!card) {
                return;
            }

            // The row sits inside the card's link: open the popup, not the project.
            event.preventDefault();
            event.stopPropagation();
            open('save', Object.assign({}, card.dataset), null);
        }

        document.addEventListener('click', openFromRow, true);
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                openFromRow(event);
            }
        }, true);

        /* ------------------------------------------------------------- popup */
        function open(mode, card, lane) {
            state = { mode: mode, card: card, lane: lane };

            el('zoneCardModalLabel').textContent = mode === 'move' ? 'Move Zone' : 'Zone Assignment';
            el('zoneCardProject').textContent = card.projectName || '';
            el('zoneCardMoveSection').classList.toggle('d-none', mode !== 'move');
            el('zoneCardFrom').textContent = card.zoneName || '';
            el('zoneCardTo').textContent = lane ? lane.name : '';

            // A Funding Manager no longer on the list is still shown, so the
            // popup never silently swaps the card to someone else.
            employeeSelect.querySelectorAll('option[data-former]').forEach(function (option) {
                option.remove();
            });

            if (card.employeeId && !employeeSelect.querySelector('option[value="' + card.employeeId + '"]')) {
                const option = document.createElement('option');
                option.value = card.employeeId;
                option.textContent = card.employeeName || 'Current assignee';
                option.dataset.former = '1';
                employeeSelect.appendChild(option);
            }

            employeeSelect.value = card.employeeId || '';
            noteInput.value = card.cardNote || '';
            reasonInput.value = '';
            followUpBox.checked = false;
            followUpFields.classList.add('d-none');
            followUpDate.value = '';
            followUpNote.value = '';
            errorBox.classList.add('d-none');
            errorBox.textContent = '';
            submitButton.disabled = false;
            submitButton.textContent = mode === 'move' ? 'Save & Move' : 'Save';
            renderFields([], '');
            fieldsLoading.classList.add('d-none');

            modal.show();

            if (mode === 'move') {
                loadFields(card, lane);
            }
        }

        followUpBox.addEventListener('change', function () {
            followUpFields.classList.toggle('d-none', !this.checked);
        });

        function showError(message) {
            errorBox.textContent = message || 'Something went wrong. Please try again.';
            errorBox.classList.remove('d-none');
        }

        function post(url, body) {
            return fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json'
                },
                body: JSON.stringify(body)
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    return { ok: response.ok, data: data };
                });
            });
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (!state) {
                return;
            }

            const card = state.card;
            const employeeChanged = employeeSelect.value !== (card.employeeId || '');
            const noteChanged = noteInput.value.trim() !== (card.cardNote || '').trim();
            const wantsFollowUp = followUpBox.checked;
            // The assignment is written only when something in it changed.
            const assignmentChanged = employeeChanged || noteChanged || wantsFollowUp;

            if (wantsFollowUp && !followUpDate.value) {
                showError('Pick a follow-up date, or untick Set Follow-up Date.');
                return;
            }

            const emptyField = Array.prototype.find.call(
                fieldsBox.querySelectorAll('[data-field-input]'),
                function (input) { return !input.value; }
            );

            if (state.mode === 'move' && emptyField) {
                showError('Fill in ' + emptyField.previousSibling.textContent + ' to move the project on.');
                emptyField.focus();
                return;
            }

            if (assignmentChanged && !employeeSelect.value) {
                showError('Choose a Funding Manager for the card note and follow-up.');
                return;
            }

            const assignment = {
                employee_id: employeeSelect.value,
                follow_up: wantsFollowUp ? 1 : 0,
                follow_up_date: wantsFollowUp ? followUpDate.value : '',
                follow_up_note: wantsFollowUp ? followUpNote.value : ''
            };

            let request;

            if (state.mode === 'move') {
                const body = {
                    project_id: card.projectId,
                    zone_id: state.lane.id,
                    note: reasonInput.value,
                    fields: fieldValues()
                };

                if (assignmentChanged) {
                    Object.assign(body, assignment, { with_assignment: 1, card_note: noteInput.value });
                }

                request = post('{{ route('zones.move') }}', body);
            } else {
                if (!assignmentChanged) {
                    modal.hide();
                    return;
                }

                request = post('{{ route('zones.assign') }}', Object.assign({
                    project_id: card.projectId,
                    note: noteInput.value
                }, assignment));
            }

            submitButton.disabled = true;
            errorBox.classList.add('d-none');

            request.then(function (result) {
                submitButton.disabled = false;

                if (!result.ok) {
                    // Fields emptied since the popup opened: ask for them here.
                    if (result.data.requires === 'zone_fields' && Array.isArray(result.data.missing_fields)) {
                        const typed = fieldValues();
                        renderFields(result.data.missing_fields, card.zoneName);
                        fieldsBox.querySelectorAll('[data-field-input]').forEach(function (input) {
                            input.value = typed[input.dataset.fieldInput] || '';
                        });
                    }
                    showError(result.data.message);
                    return;
                }

                modal.hide();

                if (window.Swal) {
                    Swal.fire({
                        icon: 'success',
                        title: state.mode === 'move' ? 'Moved to ' + state.lane.name : 'Saved',
                        showConfirmButton: false,
                        timer: 1400
                    });
                }

                // The Zones tab redraws the board on this event.
                document.dispatchEvent(new CustomEvent('zone:moved', { detail: result.data }));
            }).catch(function () {
                submitButton.disabled = false;
                showError('The request could not be sent. Please try again.');
            });
        });
    });
</script>
