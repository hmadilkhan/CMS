{{-- The projects board's card popup, in two modes:

     - "move": a card was dragged to another lane of its department. The popup
       carries the assignee, card note and an optional follow-up, and "Save &
       Move" sends them WITH the move in one request (moveProject's
       `with_assignment`), so a refused move saves nothing.
     - "save": the card's "Assigned To" row was clicked. Same popup, no move;
       "Save" goes to projects.assign, exactly like the project page's control.

     Only Super Admin / Admin / Manager may change the assignment
     (User::canAssignProjects); anyone else who drags a card sees it read-only
     and gets a plain "Move". Cards are re-rendered by ajax, so every handler is
     delegated; the card's data comes from projects/partial/board-card-attrs and
     the assignee lists from #boardCardContext in the fragment. --}}
<style>
    /* Dragging: the card being carried fades, the lanes it may go to are outlined. */
    [data-board-card][draggable="true"] {
        cursor: grab;
    }

    .board-card-dragging {
        opacity: 0.45;
    }

    .board-lane-target {
        outline: 2px dashed var(--solen-primary-border-stronger);
        outline-offset: -2px;
        border-radius: 12px;
        min-height: 120px;
    }

    .board-lane-over {
        outline-color: var(--solen-primary);
        background: rgba(240, 122, 36, 0.06);
    }

    /* The "Assigned To" row reads exactly as before; a pencil shows on hover. */
    .board-assign-trigger {
        cursor: pointer;
        border-radius: 6px;
    }

    .board-assign-trigger:hover .info-value,
    .board-assign-trigger:focus .info-value {
        text-decoration: underline;
    }

    .board-assign-pencil {
        font-size: 0.8em;
        margin-left: 0.25rem;
        opacity: 0;
        transition: opacity 0.15s;
    }

    .board-assign-trigger:hover .board-assign-pencil,
    .board-assign-trigger:focus .board-assign-pencil {
        opacity: 0.8;
    }

    #boardCardModal .form-control,
    #boardCardModal .form-select {
        border-radius: 12px;
        border: 2px solid var(--solen-primary-border-strong);
        color: var(--solen-warm-text);
    }

    #boardCardModal .board-card-move-line {
        background: var(--solen-primary-soft);
        border-radius: 10px;
        padding: 0.6rem 0.9rem;
        color: var(--solen-warm-text);
        font-weight: 600;
    }
</style>

<div class="modal fade" id="boardCardModal" tabindex="-1" aria-labelledby="boardCardModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content" style="border-radius: 20px; border: none; box-shadow: 0 10px 40px rgba(0,0,0,0.2);">
            <div class="modal-header"
                style="background: var(--solen-gradient); border-radius: 20px 20px 0 0; padding: 1.25rem 1.5rem; border: none;">
                <h5 class="modal-title fw-bold text-white" id="boardCardModalLabel"></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="boardCardForm">
                <div class="modal-body" style="padding: 1.5rem 2rem;">
                    <p class="mb-3">
                        <span class="text-muted d-block small">Project</span>
                        <span class="fw-bold" id="boardCardProject"></span>
                    </p>

                    <div class="board-card-move-line mb-3" id="boardCardMoveLine">
                        <i class="icofont-exchange me-2"></i><span id="boardCardFrom"></span>
                        <i class="icofont-long-arrow-right mx-2"></i><span id="boardCardTo"></span>
                    </div>

                    {{-- Editable: those who may assign. --}}
                    <div id="boardCardEditable">
                        <div class="mb-3">
                            <label for="boardCardEmployee" class="form-label fw-bold">
                                <i class="icofont-user-alt-3 me-2"></i>Assigned To
                            </label>
                            <select id="boardCardEmployee" class="form-select"></select>
                            <div class="form-text">Changing the person sends them the usual assignment email.</div>
                        </div>

                        <div class="mb-3">
                            <label for="boardCardNote" class="form-label fw-bold">
                                <i class="icofont-ui-note me-2"></i>Card Note
                            </label>
                            <textarea id="boardCardNote" class="form-control" rows="3"
                                placeholder="The note shown at the bottom of the card"></textarea>
                        </div>

                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" id="boardCardFollowUp">
                            <label class="form-check-label fw-bold" for="boardCardFollowUp">
                                <i class="icofont-calendar me-2"></i>Set Follow-up Date
                            </label>
                        </div>

                        <div id="boardCardFollowUpFields" class="d-none">
                            <div class="mb-3">
                                <label for="boardCardFollowUpDate" class="form-label fw-bold">Follow-up Date</label>
                                <input type="date" class="form-control" id="boardCardFollowUpDate">
                            </div>
                            <div class="mb-1">
                                <label for="boardCardFollowUpNote" class="form-label fw-bold">Follow-up Note
                                    <span class="text-muted fw-normal">(optional - the card note is used when empty)</span></label>
                                <textarea id="boardCardFollowUpNote" class="form-control" rows="2"></textarea>
                            </div>
                        </div>
                    </div>

                    {{-- Read-only: everyone else, who may still move the card. --}}
                    <div id="boardCardReadOnly">
                        <p class="mb-2">
                            <span class="text-muted d-block small">Assigned To</span>
                            <span class="fw-bold" id="boardCardEmployeeText"></span>
                        </p>
                        <p class="mb-0">
                            <span class="text-muted d-block small">Card Note</span>
                            <span id="boardCardNoteText" style="white-space: pre-line;"></span>
                        </p>
                    </div>

                    <div id="boardCardError" class="alert alert-danger mt-3 mb-0 d-none"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="boardCardSubmit"></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    {{-- Bootstrap's bundle is loaded at the end of the layout, so wait for it. --}}
    document.addEventListener('DOMContentLoaded', function () {
        const modalElement = document.getElementById('boardCardModal');

        if (!modalElement) {
            return;
        }

        const modal = new bootstrap.Modal(modalElement);
        const el = function (id) { return document.getElementById(id); };
        const form = el('boardCardForm');
        const employeeSelect = el('boardCardEmployee');
        const noteInput = el('boardCardNote');
        const followUpBox = el('boardCardFollowUp');
        const followUpFields = el('boardCardFollowUpFields');
        const followUpDate = el('boardCardFollowUpDate');
        const followUpNote = el('boardCardFollowUpNote');
        const errorBox = el('boardCardError');
        const submitButton = el('boardCardSubmit');

        // Drag only with a mouse: on a phone a finger scrolling a lane would
        // pick cards up. There, a tap opens the project as before.
        const canDrag = window.matchMedia('(pointer: fine)').matches;

        let dragged = null;   // the card being carried (its dataset)
        let state = null;     // what the open popup is for

        function context() {
            const node = el('boardCardContext');

            try {
                return node ? JSON.parse(node.textContent) : {};
            } catch (e) {
                return {};
            }
        }

        function clearLaneMarks() {
            document.querySelectorAll('.board-lane-target, .board-lane-over').forEach(function (lane) {
                lane.classList.remove('board-lane-target', 'board-lane-over');
            });
        }

        function acceptsDrop(lane) {
            return dragged
                && lane
                && lane.dataset.droppable === '1'
                && lane.dataset.laneId !== dragged.laneId
                && lane.dataset.departmentId === dragged.departmentId;
        }

        /* -------------------------------------------------------------- drag */
        document.addEventListener('dragstart', function (event) {
            const card = event.target.closest && event.target.closest('[data-board-card][draggable="true"]');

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
            card.classList.add('board-card-dragging');

            document.querySelectorAll('[data-board-lane]').forEach(function (lane) {
                if (acceptsDrop(lane)) {
                    lane.classList.add('board-lane-target');
                }
            });
        });

        document.addEventListener('dragend', function () {
            document.querySelectorAll('.board-card-dragging').forEach(function (card) {
                card.classList.remove('board-card-dragging');
            });
            clearLaneMarks();
            dragged = null;
        });

        document.addEventListener('dragover', function (event) {
            const lane = event.target.closest && event.target.closest('[data-board-lane]');

            if (!acceptsDrop(lane)) {
                return;
            }

            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            document.querySelectorAll('.board-lane-over').forEach(function (other) {
                if (other !== lane) {
                    other.classList.remove('board-lane-over');
                }
            });
            lane.classList.add('board-lane-over');
        });

        document.addEventListener('drop', function (event) {
            const lane = event.target.closest && event.target.closest('[data-board-lane]');

            if (!acceptsDrop(lane)) {
                return;
            }

            event.preventDefault();
            open('move', dragged, { id: lane.dataset.laneId, name: lane.dataset.laneName });
        });

        /* ------------------------------------------------ Assigned To click */
        function openFromRow(event) {
            const row = event.target.closest && event.target.closest('[data-board-assign]');

            if (!row) {
                return;
            }

            const card = row.closest('[data-board-card]');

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
        function fillEmployees(card, assignees) {
            const list = (assignees[card.departmentId] || []).slice();

            // The current assignee stays pickable even when not on the list
            // (e.g. the department's manager), so "no change" is always possible.
            if (card.employeeId && !list.some(function (e) { return String(e.id) === card.employeeId; })) {
                list.unshift({ id: card.employeeId, name: card.employeeName || 'Current assignee' });
            }

            employeeSelect.innerHTML = '';
            list.forEach(function (employee) {
                const option = document.createElement('option');
                option.value = employee.id;
                option.textContent = employee.name;
                employeeSelect.appendChild(option);
            });
            employeeSelect.value = card.employeeId || '';
        }

        function open(mode, card, lane) {
            const ctx = context();
            const canAssign = !!ctx.canAssign;

            state = { mode: mode, card: card, lane: lane, canAssign: canAssign };

            el('boardCardModalLabel').textContent = mode === 'move' ? 'Move Project' : 'Assignment';
            el('boardCardProject').textContent = card.projectName || '';
            el('boardCardMoveLine').classList.toggle('d-none', mode !== 'move');
            el('boardCardFrom').textContent = card.laneName || '';
            el('boardCardTo').textContent = lane ? lane.name : '';

            el('boardCardEditable').classList.toggle('d-none', !canAssign);
            el('boardCardReadOnly').classList.toggle('d-none', canAssign);
            el('boardCardEmployeeText').textContent = card.employeeName || '-';
            el('boardCardNoteText').textContent = card.cardNote || 'Currently no notes attached';

            if (canAssign) {
                fillEmployees(card, ctx.assignees || {});
            }

            noteInput.value = card.cardNote || '';
            followUpBox.checked = false;
            followUpFields.classList.add('d-none');
            followUpDate.value = '';
            followUpNote.value = '';
            errorBox.classList.add('d-none');
            errorBox.innerHTML = '';
            submitButton.disabled = false;
            submitButton.textContent = mode === 'move' ? (canAssign ? 'Save & Move' : 'Move') : 'Save';

            modal.show();
        }

        followUpBox.addEventListener('change', function () {
            followUpFields.classList.toggle('d-none', !this.checked);
        });

        function showError(data) {
            const escape = function (text) {
                const div = document.createElement('div');
                div.textContent = text == null ? '' : String(text);
                return div.innerHTML;
            };

            let html = escape(data.reason || data.error || data.message || 'Something went wrong. Please try again.');

            // The move refusals that say where to go and fill something in.
            if (Array.isArray(data.steps) && data.steps.length) {
                html += '<ol class="mb-0 mt-2">' + data.steps.map(function (step) {
                    return '<li>' + escape(step) + '</li>';
                }).join('') + '</ol>';
            }

            errorBox.innerHTML = html;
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
                    // moveProject answers some failures with HTTP 200 and a status in the body.
                    return { ok: response.ok && (!data.status || Number(data.status) === 200), data: data };
                });
            });
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (!state) {
                return;
            }

            const card = state.card;
            const employeeChanged = state.canAssign && employeeSelect.value !== (card.employeeId || '');
            const noteChanged = state.canAssign && noteInput.value.trim() !== (card.cardNote || '').trim();
            const wantsFollowUp = state.canAssign && followUpBox.checked;

            if (wantsFollowUp && !followUpDate.value) {
                showError({ error: 'Pick a follow-up date, or untick Set Follow-up Date.' });
                return;
            }

            let request;

            if (state.mode === 'move') {
                const body = {
                    projectId: card.projectId,
                    taskId: card.taskId,
                    departmentId: card.departmentId,
                    subDepartmentId: state.lane.id
                };

                if (state.canAssign) {
                    Object.assign(body, {
                        with_assignment: 1,
                        employee: employeeChanged ? employeeSelect.value : '',
                        assign_notes: noteInput.value,
                        follow_up: wantsFollowUp ? 1 : 0,
                        follow_up_date: wantsFollowUp ? followUpDate.value : '',
                        follow_up_notes: wantsFollowUp ? followUpNote.value : ''
                    });
                }

                request = post('{{ route('move.project') }}', body);
            } else {
                if (!employeeChanged && !noteChanged && !wantsFollowUp) {
                    modal.hide();
                    return;
                }

                request = post('{{ route('projects.assign') }}', {
                    project_id: card.projectId,
                    task_id: card.taskId,
                    department_id: card.departmentId,
                    sub_department_id: card.laneId,
                    employee: employeeChanged ? employeeSelect.value : '',
                    notes: noteInput.value,
                    follow_up: wantsFollowUp ? 1 : 0,
                    follow_up_date: wantsFollowUp ? followUpDate.value : '',
                    follow_up_notes: wantsFollowUp ? followUpNote.value : ''
                });
            }

            submitButton.disabled = true;
            errorBox.classList.add('d-none');

            request.then(function (result) {
                submitButton.disabled = false;

                if (!result.ok) {
                    showError(result.data);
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

                // Redraw the board so the card shows where it is now.
                if (typeof projectList === 'function') {
                    projectList();
                }
            }).catch(function () {
                submitButton.disabled = false;
                showError({ error: 'The request could not be sent. Please try again.' });
            });
        });
    });
</script>
