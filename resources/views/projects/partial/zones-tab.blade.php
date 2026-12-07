{{-- The Zones section, inside Project Activity and built from the same pieces as
     the department section above it: the same tab bar, the same notes/files
     grid, the same panel under the notes column.

     EVERY zone gets a tab, not only the ones the project has been through - the
     others simply open empty and can be filled in ahead of time. Notes and files
     belong to the project + that one zone. The tab the page opens on is the zone
     the project is in right now. --}}
@php
    $currentZoneId = $project->zone_id;
    $activeZone = $zoneTabs->firstWhere('id', $currentZoneId) ?? $zoneTabs->first();
    $activeZoneId = optional($activeZone)->id;
    $zoneDays = $project->zone_entered_at
        ? (int) $project->zone_entered_at->startOfDay()->diffInDays(now()->startOfDay())
        : null;
    $zoneAssignment = $project->zoneAssignment()->with('employee:id,name')->first();
    $zoneNote = trim((string) optional($zoneAssignment)->note);
    $operationsDepartment = optional($project->department)->name;
    $operationsSubDepartment = optional($project->subdepartment()->withTrashed()->first())->name;
@endphp

<div class="col-md-12 {{ ($zonesFirst ?? false) ? '' : 'mt-5' }}">
    <div class="department-detail-heading">
        <span><i class="icofont-layers me-2"></i>Zones</span>
    </div>

    {{-- One bar, aligned with the tab strip below it: where the project stands
         on the left, the only action on the right. --}}
    <div class="zone-status-bar">
        <div class="zone-status-info">
            <span class="zone-status-label">Current Zone</span>
            <span class="zone-status-name">{{ optional($project->zone)->name ?? 'No zone' }}</span>
            <span class="zone-status-meta">
                @if ($zoneDays === null)
                    No move recorded
                @elseif ($zoneDays === 0)
                    Moved here today
                @else
                    {{ $zoneDays }} {{ $zoneDays === 1 ? 'day' : 'days' }} in this zone
                @endif
            </span>
            {{-- Where the project stands in Operations, for a user who opened it
                 from the Zones board and cannot see the department section. --}}
            <span class="zone-status-department" title="Current department in Operations">
                <i class="icofont-briefcase zone-status-department-icon"></i>
                <span class="zone-status-department-text">
                    <span class="zone-status-label">Department</span>
                    <span class="zone-status-department-path">
                        <span class="zone-status-department-name">{{ $operationsDepartment ?: '-' }}</span>
                        @if ($operationsSubDepartment)
                            <i class="icofont-rounded-right zone-status-department-sep"></i>
                            <span class="zone-status-department-sub">{{ $operationsSubDepartment }}</span>
                        @endif
                    </span>
                </span>
            </span>
            {{-- The funding side's own assignee, not the department task's
                 "Assigned:" in the page header - see ZoneAssignmentService. --}}
            <span class="zone-status-meta" id="zoneAssigneeMeta">
                <i class="icofont-user-alt-3 me-1"></i>{{ optional(optional($zoneAssignment)->employee)->name ?? 'Unassigned' }}
            </span>
            {{-- One line by default; Show more opens the whole note on its own
                 line under the bar, Show less folds it back. --}}
            @if ($zoneNote !== '')
                <span class="zone-status-meta zone-status-note">
                    <i class="icofont-ui-note me-1"></i>
                    <span class="zone-status-note-text">{{ $zoneNote }}</span>
                    @if (\Illuminate\Support\Str::length($zoneNote) > 45 || str_contains($zoneNote, "\n"))
                        <button type="button" class="btn btn-link p-0 zone-status-note-toggle" aria-expanded="false"
                            onclick="var box = this.closest('.zone-status-note'); var open = box.classList.toggle('is-expanded'); this.textContent = open ? 'Show less' : 'Show more'; this.setAttribute('aria-expanded', open);">Show more</button>
                    @endif
                </span>
            @endif
        </div>
        <div class="zone-status-actions">
            <button type="button" class="btn btn-primary btn-sm zone-status-action" data-bs-toggle="modal"
                data-bs-target="#zoneAssignModal">
                <i class="icofont-users-alt-4 me-1"></i>Assign
            </button>
            <button type="button" class="btn btn-primary btn-sm zone-status-action" data-zone-move
                data-project-id="{{ $project->id }}"
                data-project-name="{{ $project->project_name }}"
                data-zone-id="{{ $project->zone_id }}">
                <i class="icofont-exchange me-1"></i>Move Zone
            </button>
        </div>
    </div>

    <ul class="nav nav-tabs project-department-tabs tab-body-header rounded justify-content-center mb-4"
        id="zoneDetailTabs" role="tablist">
        @foreach ($zoneTabs as $zone)
            @php $isCurrentZone = $zone->id == $activeZoneId; @endphp
            <li class="nav-item" role="presentation">
                <button class="nav-link {{ $isCurrentZone ? 'active' : '' }}"
                    id="zone-detail-tab-{{ $zone->id }}"
                    data-bs-toggle="tab"
                    data-bs-target="#zone-detail-{{ $zone->id }}"
                    type="button"
                    role="tab"
                    aria-controls="zone-detail-{{ $zone->id }}"
                    aria-selected="{{ $isCurrentZone ? 'true' : 'false' }}">
                    <span class="department-detail-tab-title">{{ str_pad($loop->iteration, 2, '0', STR_PAD_LEFT) . ' ' . $zone->name }}</span>
                </button>
            </li>
        @endforeach
    </ul>

    <div class="tab-content" id="zoneDetailTabsContent">
        @foreach ($zoneTabs as $zone)
            @php $isCurrentZone = $zone->id == $activeZoneId; @endphp
            <div class="tab-pane fade {{ $isCurrentZone ? 'show active' : '' }}"
                id="zone-detail-{{ $zone->id }}"
                role="tabpanel"
                aria-labelledby="zone-detail-tab-{{ $zone->id }}">

                <div class="row clearfix sample-activity-grid">
                    <div class="col-lg-8 col-md-12 mb-3 sample-notes-column">
                        @livewire('project.notes-section', ['projectId' => $project->id, 'taskId' => $task->id, 'departmentId' => $project->department_id, 'projectDepartmentId' => $project->department_id, 'ghost' => $ghost, 'viewSource' => 'crm', 'zoneId' => $zone->id, 'projectZoneId' => $currentZoneId, 'sectionTitle' => $zone->name . ' Notes'], key('zone-notes-' . $zone->id))

                        {{-- Every field this tab collects, from ZoneService::tabFields():
                             NTP - NTP Submittal Date; M1 - NTP Approval Date + M1
                             Submittal Date; M2 - M1 Approval Date + M2 Submittal
                             Date + M2 Approval Date. An approval date is filed in
                             the zone AFTER the one it approves, but it still belongs
                             to that zone, so its finance milestones are unchanged.
                             No zone move is gated on any of them. Editable in the
                             project's current zone only, like the notes and files
                             beside it. --}}
                        @php
                            $zoneTabFields = app(\App\Services\ZoneService::class)->tabFields($zone);
                            $followUps = app(\App\Services\DocumentFollowUpService::class);
                            /* A project field a chase is waiting on stays writable wherever
                               the project's zone is - filing it is what releases the project. */
                            $awaitedFields = collect($zoneTabFields)
                                ->filter(fn($field) => $field['kind'] === \App\Services\ZoneService::FIELD_COLUMN
                                    && $followUps->isAwaitingColumn($project, $field['column']))
                                ->keys();
                            $canSaveZoneFields = $isCurrentZone || $awaitedFields->isNotEmpty();
                        @endphp
                        @if (!empty($zoneTabFields))
                            <div class="project-section-panel">
                                <div class="project-section-header">
                                    <i class="icofont-list me-2"></i>{{ $zone->name }} Fields
                                </div>
                                <div class="department-fields-frame">
                                    {{-- A real form with a real action: the script below
                                         saves it with fetch, but if that script never
                                         runs the browser posts it normally and the save
                                         still happens, instead of the button doing
                                         nothing at all. --}}
                                    <form class="row zone-fields-form" data-zone-fields method="POST"
                                        action="{{ route('zones.fields') }}"
                                        data-project-id="{{ $project->id }}" data-zone-id="{{ $zone->id }}">
                                        @csrf
                                        <input type="hidden" name="project_id" value="{{ $project->id }}">
                                        <input type="hidden" name="zone_id" value="{{ $zone->id }}">
                                        @foreach ($zoneTabFields as $input => $field)
                                            <div class="col-sm-6 mb-3">
                                                <label class="form-label"
                                                    for="zone-field-{{ $zone->id }}-{{ $input }}">{{ $field['label'] }}</label>
                                                <input class="form-control" type="{{ $field['type'] }}"
                                                    id="zone-field-{{ $zone->id }}-{{ $input }}"
                                                    name="{{ $input }}"
                                                    value="{{ app(\App\Services\ZoneService::class)->tabFieldValue($project, $field) }}"
                                                    @disabled(!$isCurrentZone && !$awaitedFields->contains($input))>
                                                @if (!$isCurrentZone && $awaitedFields->contains($input))
                                                    <small class="text-muted">This project is waiting on this date
                                                        before it can leave its installation lane.</small>
                                                @endif
                                            </div>
                                        @endforeach
                                        @if ($canSaveZoneFields)
                                            <div class="col-12 d-flex align-items-center gap-2">
                                                <button type="submit" class="btn btn-primary btn-sm">
                                                    <i class="icofont-save me-1"></i>Save
                                                </button>
                                                <span class="zone-fields-feedback small"></span>
                                            </div>
                                        @endif
                                    </form>
                                </div>
                            </div>
                        @endif

                        <div class="project-section-panel">
                            <div class="project-section-header">
                                <i class="icofont-history me-2"></i>Zone History
                            </div>
                            <div class="department-fields-frame">
                                @forelse ($zoneHistory as $movement)
                                    <div class="zone-history-item">
                                        <div>
                                            <strong>{{ optional($movement->fromZone)->name ?? 'Enrolled' }}</strong>
                                            <i class="icofont-long-arrow-right mx-1"></i>
                                            <strong>{{ optional($movement->toZone)->name }}</strong>
                                            @if ($movement->is_auto)
                                                <span class="badge bg-secondary ms-2">Automatic</span>
                                            @endif
                                        </div>
                                        @if ($movement->note)
                                            <div class="mt-1">{{ $movement->note }}</div>
                                        @endif
                                        <div class="zone-history-meta mt-1">
                                            <i class="icofont-user me-1"></i>{{ optional($movement->user)->name ?? 'System' }}
                                            <i class="icofont-clock-time ms-3 me-1"></i>{{ $movement->created_at->format('m/d/Y H:i') }}
                                        </div>
                                    </div>
                                @empty
                                    <div class="text-muted fst-italic">No zone movements yet.</div>
                                @endforelse
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-4 col-md-12 mb-3 sample-files-column">
                        @livewire('project.enhanced-files-section', ['projectId' => $project->id, 'taskId' => $task->id, 'departmentId' => $project->department_id, 'projectDepartmentId' => $project->department_id, 'ghost' => $ghost, 'viewSource' => 'crm', 'zoneId' => $zone->id, 'projectZoneId' => $currentZoneId, 'sectionTitle' => $zone->name . ' Files', 'sectionIcon' => 'icofont-files-stack'], key('zone-files-' . $zone->id))
                    </div>
                </div>
            </div>
        @endforeach
    </div>
</div>
{{-- The move modal itself is included at the end of the page, outside the tab
     panes, so Bootstrap can stack it normally. --}}

<script>
    {{-- This whole section is server-rendered, so a move made from this page has
         to reload it: the status bar, which tab is editable and which fields the
         move just filled in all change at once. --}}
    document.addEventListener('zone:moved', function () {
        window.location.reload();
    });

    {{-- One delegated handler for every zone's field form: the panes are all in
         the DOM already, but the forms are Livewire's neighbours and a rerender
         next door must not cost us the binding. --}}
    document.addEventListener('submit', function (event) {
        const form = event.target.closest('[data-zone-fields]');

        if (!form) {
            return;
        }

        event.preventDefault();

        const button = form.querySelector('button[type="submit"]');
        const feedback = form.querySelector('.zone-fields-feedback');
        const payload = {
            project_id: form.dataset.projectId,
            zone_id: form.dataset.zoneId
        };

        form.querySelectorAll('input[name]').forEach(function (input) {
            if (input.type === 'hidden' || input.name === '_token') {
                return;
            }

            payload[input.name] = input.value;
        });

        if (button) {
            button.disabled = true;
        }

        if (feedback) {
            feedback.textContent = '';
            feedback.className = 'zone-fields-feedback small';
        }

        fetch('{{ route('zones.fields') }}', {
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
                if (button) {
                    button.disabled = false;
                }

                if (!feedback) {
                    return;
                }

                feedback.textContent = result.ok
                    ? (result.data.message || 'Saved.')
                    : (result.data.message || 'The fields could not be saved.');
                feedback.className = 'zone-fields-feedback small ' + (result.ok ? 'text-success' : 'text-danger');

                {{-- Saving a zone field can move the project out of the lane it
                     was parked in, and the rest of this page still shows the old
                     one. Reload so what is on screen is what was just saved. --}}
                if (result.ok) {
                    window.setTimeout(function () {
                        window.location.reload();
                    }, 800);
                }
            })
            .catch(function () {
                if (button) {
                    button.disabled = false;
                }

                if (feedback) {
                    feedback.textContent = 'The fields could not be saved. Please try again.';
                    feedback.className = 'zone-fields-feedback small text-danger';
                }
            });
    });
</script>
