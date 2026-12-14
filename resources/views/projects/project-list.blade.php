{{-- How many projects "Hide New Construction" left out; read by projectList() for the count beside the box. --}}
<span id="projectListHiddenNc" data-count="{{ (int) ($hiddenNewConstruction ?? 0) }}" hidden></span>
<style>
    .project-list-zoom-shell {
        width: 111.111%;
        transform: scale(0.9);
        transform-origin: top left;
    }

    @supports (zoom: 0.9) {
        .project-list-zoom-shell {
            width: 100%;
            transform: none;
            zoom: 0.9;
        }
    }

    .blink {
        animation: blinker 1s linear infinite;
    }

    @keyframes blinker {
        50% {
            opacity: 0;
        }
    }

    .project-card {
        transition: all 0.3s ease;
        border: 1px solid var(--solen-primary-border-stronger) !important;
        border-radius: 12px;
        overflow: hidden;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
        margin: 0 0.75rem;
    }

    .project-card:hover {
        transform: translateY(-5px);
        box-shadow: 0 8px 20px rgba(0, 0, 0, 0.15);
    }

    .project-header {
        background: #ffffff;
        border-bottom: 1px solid var(--solen-primary-border);
        padding: 1rem;
        color: var(--solen-warm-text);
    }

    .project-header .text-white {
        color: var(--solen-warm-text) !important;
    }

    .project-header img {
        border-color: var(--solen-primary-border-stronger) !important;
    }

    /* Site Label and #code under the name: what tells same-name projects apart. */
    .project-site-line {
        font-size: 12px;
        font-weight: 600;
        color: #A0582A;
        margin-top: 2px;
    }

    .days-badge {
        background: rgba(245, 158, 11, 0.1);
        backdrop-filter: blur(10px);
        color: var(--solen-warm-text);
        padding: 0.4rem 0.8rem;
        border-radius: 20px;
        font-weight: 600;
    }

    /* New Construction project (projects.is_adu) - shown beside the days. */
    .nc-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 28px;
        height: 28px;
        margin-right: 0.35rem;
        border-radius: 50%;
        background: #E0EAFF;
        color: #1E3A8A;
        font-size: 15px;
    }

    .project-header .icofont-email {
        color: var(--solen-primary-dark) !important;
    }

    .info-row {
        padding: 0.5rem 0;
        border-bottom: 1px solid #f0f0f0;
    }

    .info-row:last-child {
        border-bottom: none;
    }

    .info-label {
        color: #6c757d;
        font-size: 0.85rem;
        font-weight: 500;
    }

    .info-value {
        font-size: 0.9rem;
        font-weight: 600;
    }

    .badge-not-initiated {
        background-color: #1d4ed8 !important;
        color: #ffffff !important;
    }

    .progress-modern {
        height: 8px;
        border-radius: 10px;
        background: #e9ecef;
    }

    .progress-modern .progress-bar {
        border-radius: 10px;
        background: var(--solen-gradient-horizontal);
    }

    .notes-section {
        background: #f8f9fa;
        border-radius: 8px;
        padding: 0.75rem;
        margin-top: 1rem;
        font-size: 0.85rem;
        color: #495057;
    }

    .department-header {
        background: transparent;
        border: 0;
        border-radius: 12px;
        padding: 0.6rem 1rem;
        box-shadow: none;
        margin-bottom: 1.5rem;
        text-align: center;
    }

    .department-header h3 {
        color: #050505;
        font-size: 1.5rem;
        margin: 0;
        letter-spacing: 0;
        width: 100%;
    }

    .department-title-wrap {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.75rem;
        flex-wrap: wrap;
    }

    .premium-filter {
        background: linear-gradient(135deg, #ffffff 0%, #f8f9fa 100%);
        border: 2px solid var(--solen-primary-border-strong);
        border-radius: 8px;
        padding: 0.5rem 1rem;
        font-weight: 600;
        color: var(--solen-primary-dark);
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
        transition: all 0.3s ease;
        cursor: pointer;
    }

    .premium-filter:hover {
        border-color: var(--solen-primary);
        box-shadow: 0 4px 12px rgba(151, 76, 18, 0.18);
        transform: translateY(-1px);
    }

    .premium-filter:focus {
        border-color: var(--solen-primary);
        box-shadow: 0 0 0 0.2rem var(--solen-primary-focus);
        outline: none;
    }

    .count-badge {
        background: var(--solen-cream-strong);
        border: 0;
        color: #050505;
        padding: 0.4rem 0.9rem;
        border-radius: 20px;
        font-size: 0.9rem;
        font-weight: 700;
        margin-left: 0;
        box-shadow: none;
        transition: all 0.3s ease;
    }

    .count-badge::after {
        content: " projects";
        font-size: 0.72rem;
        font-weight: 600;
        opacity: 0.86;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }

    .no-results-message {
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        border: 2px dashed #dee2e6;
        border-radius: 12px;
        padding: 3rem 2rem;
        text-align: center;
        margin: 1rem;
        display: none;
    }

    .no-results-message i {
        font-size: 3rem;
        color: #6c757d;
        margin-bottom: 1rem;
    }

    .no-results-message h5 {
        color: var(--solen-primary-dark);
        font-weight: 600;
        margin-bottom: 0.5rem;
    }

    .no-results-message p {
        color: #6c757d;
        margin: 0;
    }

    .project-link {
        display: block;
        color: inherit;
        text-decoration: none;
    }

    .project-link:hover,
    .project-link:focus {
        color: inherit;
        text-decoration: none;
    }

    @media (max-width: 991px) {
        .department-header {
            padding: 1rem;
        }

        .department-header .premium-filter {
            position: static !important;
            width: 100% !important;
            margin: 1rem 0 0 !important;
        }
    }
</style>
<div class="project-list-zoom-shell">
    @if ($value == 'all')
        @foreach ($departments as $department)
            @php
                $collections = $projects
                    ->filter(function ($item) use ($department) {
                        return $item->department_id == $department->id;
                    })
                    ->values();
            @endphp
            <div class="container-fluid py-2">
                <div class="department-header">
                    <h3 class="fw-bold">
                        <span class="department-title-wrap">
                            <span><i class="icofont-tasks me-2"></i>{{ $department->name }}</span>
                            <span class="count-badge">{{ count($collections) }}</span>
                        </span>
                    </h3>
                </div>
                <div class="d-flex flex-row flex-nowrap overflow-auto" style="padding: 0.5rem 0; margin-top: -0.5rem;">
                    @if (count($collections) > 0)
                        @foreach ($collections as $project)
                            @php
                                $acceptanceStatus = 'Not Initiated';
                                $acceptanceClass = '';
                                if (!empty($project->projectAcceptance)) {
                                    if ($project->projectAcceptance->status == 0) {
                                        $acceptanceStatus = 'Pending';
                                        $acceptanceClass = 'text-warning';
                                    } elseif ($project->projectAcceptance->status == 1) {
                                        $acceptanceStatus = 'Approved';
                                        $acceptanceClass = 'text-success';
                                    } elseif ($project->projectAcceptance->status == 2) {
                                        $acceptanceStatus = 'Rejected';
                                        $acceptanceClass = 'text-danger';
                                    }
                                }
                            @endphp
                            <a href="{{ url('projects/' . $project->id) }}"
                                class="col-xxxl-3 col-xxl-3 col-xl-4 col-lg-4 col-md-6 col-sm-12 project-link"
                                style="cursor:pointer; min-width: 320px; max-width: 380px; padding: 0.5rem;">
                                <div class="card project-card border-0">
                                    <div class="project-header">
                                        <div class="d-flex align-items-center justify-content-between">
                                            <div class="d-flex align-items-center flex-grow-1 min-w-0">
                                                <img src="{{ $project->customer->salespartner->image != '' ? asset('storage/salespartners/' . $project->customer->salespartner->image) : asset('assets/images/profile_av.png') }}"
                                                    alt="" class="rounded-circle flex-shrink-0"
                                                    style="width: 45px; height: 45px; object-fit: cover; border: 3px solid rgba(255,255,255,0.3);">
                                                <div class="ms-3 min-w-0">
                                                    <h5 class="mb-0 fw-bold text-truncate" style="max-width: 150px; color: #050505;"
                                                        title="{{ $project->display_name }}">{{ $project->name_without_label }}</h5>
                                                    <div class="project-site-line text-truncate" style="max-width: 150px;">{{ $project->site_line }}</div>
                                                </div>
                                            </div>
                                            <div class="d-flex align-items-center ms-2 flex-shrink-0">
                                                @if ($project->is_adu)
                                                    <span class="nc-badge" title="New Construction" aria-label="New Construction"><i class="icofont-under-construction-alt"></i></span>
                                                @endif
                                                <span class="days-badge">
                                                    @if (empty($project->pto_approval_date))
                                                        {{ now()->diffInDays(Carbon\Carbon::parse($project->customer->sold_date)) }}
                                                    @else
                                                        {{ Carbon\Carbon::parse($project->pto_approval_date)->diffInDays(Carbon\Carbon::parse($project->customer->sold_date)) }}
                                                    @endif
                                                    <small>d</small>
                                                </span>
                                                @if ($project->viewed_emails_count)
                                                    <i class="icofont-email text-white blink fs-5 ms-2"></i>
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-body" style="overflow-wrap: break-word; word-wrap: break-word;">
                                        {{-- <div class="info-row d-flex justify-content-between align-items-center">
                                        <span class="info-label"><i class="icofont-code-alt me-2"></i>Project
                                            Code</span>
                                        <span
                                            class="info-value text-success text-truncate ms-2">{{ $project->code }}</span>
                                    </div>
                                    <div class="info-row d-flex justify-content-between align-items-center">
                                        <span class="info-label"><i class="icofont-ui-user me-2"></i>Sales
                                            Partner</span>
                                        <span
                                            class="info-value text-success text-truncate ms-2">{{ $project->customer->salespartner->name }}</span>
                                    </div> --}}
                                        <div class="info-row d-flex justify-content-between align-items-center">
                                            <span class="info-label"><i class="icofont-ui-user me-2"></i>Finance</span>
                                            <span
                                                class="info-value text-success text-truncate ms-2">{{ $project->customer->finances->finance->name }}</span>
                                        </div>
                                        <div class="info-row d-flex justify-content-between align-items-center">
                                            <span class="info-label"><i
                                                    class="icofont-sand-clock me-2"></i>Status</span>
                                            <span
                                                class="badge bg-danger text-truncate ms-2">{{ $project->assignedPerson[0]->status }}</span>
                                        </div>
                                        <div class="info-row d-flex justify-content-between align-items-center">
                                            <span class="info-label"><i class="icofont-group-students me-2"></i>Assigned
                                                To</span>
                                            <span
                                                class="info-value text-truncate ms-2">{{ $project->assignedPerson[0]->employee->name }}</span>
                                        </div>
                                        <div class="info-row d-flex justify-content-between align-items-center">
                                            <span class="info-label"><i
                                                    class="icofont-check-circled me-2"></i>Acceptance</span>
                                            <span
                                                class="badge {{ $acceptanceStatus == 'Not Initiated' ? 'badge-not-initiated' : 'bg-' . ($acceptanceClass == 'text-success' ? 'success' : ($acceptanceClass == 'text-warning' ? 'warning' : 'secondary')) }} text-truncate ms-2">{{ $acceptanceStatus }}</span>
                                        </div>
                                        <div class="mt-3">
                                            <div class="d-flex justify-content-between align-items-center mb-2">
                                                <span class="info-label">Progress</span>
                                                <span class="fw-bold"
                                                    style="color: #2c3e50;">{{ ($project->department_id / 8) * 100 }}%</span>
                                            </div>
                                            <div class="progress progress-modern">
                                                <div class="progress-bar" role="progressbar"
                                                    style="width: {{ ($project->department_id / 8) * 100 }}%;"
                                                    aria-valuenow="{{ ($project->department_id / 8) * 100 }}"
                                                    aria-valuemin="0" aria-valuemax="100"></div>
                                            </div>
                                        </div>

                                        @if (!empty($project->notes) && $project->notes->assign_to_notes != '')
                                            <div class="notes-section">
                                                <i
                                                    class="icofont-ui-note me-2"></i>{{ $project->notes->assign_to_notes }}
                                            </div>
                                        @endif

                                    </div>
                                </div>
                            </a>
                        @endforeach
                    @else
                        <div class="col-xxl-12 col-xl-12 col-lg-12 col-md-12 col-sm-12 ">
                            <div class="card">
                                <div class="card-body">
                                    <h5>No Records found</h5>
                                </div>
                            </div>
                        </div>
                    @endif

                </div>
            </div>
        @endforeach
    @else
        @foreach ($subdepartments as $subdepartment)
            @php
                $collections = $projects
                    ->filter(function ($item) use ($subdepartment) {
                        return $item->sub_department_id == $subdepartment->id;
                    })
                    ->values();
                $displayCount =
                    $subdepartment->id == 21
                        ? $ghostProjects
                            ->filter(function ($project) {
                                return !empty($project->assignedPerson[0]) &&
                                    $project->assignedPerson[0]->status == 'In-Progress';
                            })
                            ->count()
                        : count($collections);
            @endphp
            <div class="container-fluid py-2">
                <div class="department-header d-flex justify-content-center align-items-center position-relative">
                    <h3 class="fw-bold mb-0">
                        <span class="department-title-wrap">
                            <span><i class="icofont-tasks me-2"></i>{{ $subdepartment->name }}</span>
                            <span class="count-badge" id="count-{{ $subdepartment->id }}">{{ $displayCount }}</span>
                        </span>
                    </h3>
                    @if (in_array($subdepartment->id, [9, 10]))
                        <select class="premium-filter position-absolute end-0 me-4" style="width: 220px;"
                            onchange="filterPermitting(this.value, {{ $subdepartment->id }})">
                            <option value="all">🔍 All Projects {{ $subdepartment->id }}</option>
                            <option value="submitted">✅ Submitted</option>
                            <option value="not_submitted">⏳ Not Submitted</option>
                        </select>
                    @elseif (in_array($subdepartment->id, [18]))
                        <select class="premium-filter position-absolute end-0 me-4" style="width: 220px;"
                            onchange="filterPTO(this.value, {{ $subdepartment->id }})">
                            <option value="all">🔍 All Projects</option>
                            <option value="submitted">✅ Submitted</option>
                            <option value="not_submitted">⏳ Not Submitted</option>
                        </select>
                    @elseif (in_array($subdepartment->department_id, [5]))
                        <select class="premium-filter position-absolute end-0 me-4" style="width: 220px;"
                            onchange="filterFinanceOption(this.value, {{ $subdepartment->id }})">
                            <option value="all">🔍 All Options</option>
                            @foreach ($financeOptions as $option)
                                <option value="{{ $option->id }}">{{ $option->name }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>
                <div class="d-flex flex-row flex-nowrap overflow-auto subdept-{{ $subdepartment->id }}"
                    style="padding: 0.5rem 0; margin-top: -0.5rem;">
                    <div class="no-results-message" id="no-results-{{ $subdepartment->id }}">
                        <i class="icofont-search-document"></i>
                        <h5>No Projects Found</h5>
                        <p>No projects match the selected filter criteria</p>
                    </div>
                    @if ($subdepartment->id != 21)
                        @if (count($collections) > 0)
                            @foreach ($collections as $project)
                                @php
                                    $acceptanceStatus = 'Not Initiated';
                                    $acceptanceClass = '';
                                    if (!empty($project->projectAcceptance)) {
                                        if ($project->projectAcceptance->status == 0) {
                                            $acceptanceStatus = 'Pending';
                                            $acceptanceClass = 'text-warning';
                                        } elseif ($project->projectAcceptance->status == 1) {
                                            $acceptanceStatus = 'Approved';
                                            $acceptanceClass = 'text-success';
                                        } elseif ($project->projectAcceptance->status == 2) {
                                            $acceptanceStatus = 'Rejected';
                                            $acceptanceClass = 'text-danger';
                                        }
                                    }
                                @endphp
                                <a href="{{ url('projects/' . $project->id) }}"
                                    class="col-xxxl-3 col-xxl-3 col-xl-4 col-lg-4 col-md-6 col-sm-12 project-item project-link"
                                    style="cursor:pointer; min-width: 320px; max-width: 380px; padding: 0.5rem;"
                                    data-submitted="{{ $project->permitting_submittion_date ? 'yes' : 'no' }}"
                                    data-pto-submitted="{{ $project->pto_submission_date ? 'yes' : 'no' }}"
                                    data-finance-option="{{ $project->customer->finances->finance_option_id ?? '' }}">
                                    <div class="card project-card border-0">
                                        <div class="project-header">
                                            <div class="d-flex align-items-center justify-content-between">
                                                <div class="d-flex align-items-center flex-grow-1 min-w-0">
                                                    <img src="{{ $project->customer->salespartner->image != '' ? asset('storage/salespartners/' . $project->customer->salespartner->image) : asset('assets/images/profile_av.png') }}"
                                                        alt="" class="rounded-circle flex-shrink-0"
                                                        style="width: 45px; height: 45px; object-fit: cover; border: 3px solid rgba(255,255,255,0.3);">
                                                    <div class="ms-3 min-w-0">
                                                        <h5 class="mb-0 fw-bold text-white text-truncate" style="max-width: 150px;"
                                                            title="{{ $project->display_name }}">{{ $project->name_without_label }}</h5>
                                                        <div class="project-site-line text-truncate" style="max-width: 150px;">{{ $project->site_line }}</div>
                                                    </div>
                                                </div>
                                                <div class="d-flex align-items-center ms-2 flex-shrink-0">
                                                    @if ($project->is_adu)
                                                        <span class="nc-badge" title="New Construction" aria-label="New Construction"><i class="icofont-under-construction-alt"></i></span>
                                                    @endif
                                                    <span class="days-badge">
                                                        @if (empty($project->pto_approval_date))
                                                            {{ now()->diffInDays(Carbon\Carbon::parse($project->customer->sold_date)) }}
                                                        @else
                                                            {{ Carbon\Carbon::parse($project->pto_approval_date)->diffInDays(Carbon\Carbon::parse($project->customer->sold_date)) }}
                                                        @endif
                                                        <small>d</small>
                                                    </span>
                                                    @if ($project->viewed_emails_count)
                                                        <i class="icofont-email text-white blink fs-5 ms-2"></i>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                        <div class="card-body"
                                            style="overflow-wrap: break-word; word-wrap: break-word;">
                                            {{-- <div class="info-row d-flex justify-content-between align-items-center">
                                            <span class="info-label"><i class="icofont-code-alt me-2"></i>Project
                                                Code</span>
                                            <span
                                                class="info-value text-success text-truncate ms-2">{{ $project->code }}</span>
                                        </div>
                                        <div class="info-row d-flex justify-content-between align-items-center">
                                            <span class="info-label"><i class="icofont-ui-user me-2"></i>Sales
                                                Partner</span>
                                            <span
                                                class="info-value text-success text-truncate ms-2">{{ $project->customer->salespartner->name }}</span>
                                        </div> --}}
                                            <div class="info-row d-flex justify-content-between align-items-center">
                                                <span class="info-label"><i
                                                        class="icofont-ui-user me-2"></i>Finance</span>
                                                <span
                                                    class="info-value text-success text-truncate ms-2">{{ $project->customer->finances->finance->name }}</span>
                                            </div>
                                            <div class="info-row d-flex justify-content-between align-items-center">
                                                <span class="info-label"><i
                                                        class="icofont-sand-clock me-2"></i>Status</span>
                                                <span
                                                    class="badge bg-danger text-truncate ms-2">{{ $project->assignedPerson[0]->status }}</span>
                                            </div>
                                            <div class="info-row d-flex justify-content-between align-items-center">
                                                <span class="info-label"><i
                                                        class="icofont-group-students me-2"></i>Assigned
                                                    To</span>
                                                <span
                                                    class="info-value text-truncate ms-2">{{ $project->assignedPerson[0]->employee->name }}</span>
                                            </div>
                                            <div class="info-row d-flex justify-content-between align-items-center">
                                                <span class="info-label"><i
                                                        class="icofont-check-circled me-2"></i>Acceptance</span>
                                                <span
                                                    class="badge {{ $acceptanceStatus == 'Not Initiated' ? 'badge-not-initiated' : 'bg-' . ($acceptanceClass == 'text-success' ? 'success' : ($acceptanceClass == 'text-warning' ? 'warning' : 'secondary')) }} text-truncate ms-2">{{ $acceptanceStatus }}</span>
                                            </div>
                                            <div class="mt-3">
                                                <div class="d-flex justify-content-between align-items-center mb-2">
                                                    <span class="info-label">Progress</span>
                                                    <span class="fw-bold"
                                                        style="color: #2c3e50;">{{ ($project->department_id / 8) * 100 }}%</span>
                                                </div>
                                                <div class="progress progress-modern">
                                                    <div class="progress-bar" role="progressbar"
                                                        style="width: {{ ($project->department_id / 8) * 100 }}%;"
                                                        aria-valuenow="{{ ($project->department_id / 8) * 100 }}"
                                                        aria-valuemin="0" aria-valuemax="100"></div>
                                                </div>
                                            </div>

                                            @if (!empty($project->notes) && $project->notes->assign_to_notes != '')
                                                <div class="notes-section">
                                                    <i
                                                        class="icofont-ui-note me-2"></i>{{ $project->notes->assign_to_notes }}
                                                </div>
                                            @else
                                                <div class="notes-section">
                                                    <i class="icofont-ui-note me-2"></i>Currently no notes attached
                                                </div>
                                            @endif

                                        </div>
                                    </div>
                                </a>
                            @endforeach
                        @else
                            <div class="col-xxl-12 col-xl-12 col-lg-12 col-md-12 col-sm-12 ">
                                <div class="card">
                                    <div class="card-body">
                                        <h5>No Records found</h5>
                                    </div>
                                </div>
                            </div>
                        @endif
                    @else
                        {{-- GHOST PROJECTS START --}}

                        @if (count($ghostProjects) > 0)
                            @foreach ($ghostProjects as $project)
                                {{-- Same guard the lane's count uses: a ghost project with no
                                     task assigned would otherwise blow up the whole board. --}}
                                @if (!empty($project->assignedPerson[0]) && $project->assignedPerson[0]->status == 'In-Progress')
                                    @php
                                        $acceptanceStatus = 'Not Initiated';
                                        $acceptanceClass = '';
                                        if (!empty($project->projectAcceptance)) {
                                            if ($project->projectAcceptance->status == 0) {
                                                $acceptanceStatus = 'Pending';
                                                $acceptanceClass = 'text-warning';
                                            } elseif ($project->projectAcceptance->status == 1) {
                                                $acceptanceStatus = 'Approved';
                                                $acceptanceClass = 'text-success';
                                            } elseif ($project->projectAcceptance->status == 2) {
                                                $acceptanceStatus = 'Rejected';
                                                $acceptanceClass = 'text-danger';
                                            }
                                        }
                                    @endphp
                                    <a href="{{ url('projects/' . $project->id . '/ghost') }}"
                                        class="col-xxxl-3 col-xxl-3 col-xl-4 col-lg-4 col-md-6 col-sm-12 project-link"
                                        style="cursor:pointer; min-width: 320px; max-width: 380px; padding: 0.5rem;">
                                        <div class="card project-card border-0">
                                            <div class="project-header">
                                                <div class="d-flex align-items-center justify-content-between">
                                                    <div class="d-flex align-items-center flex-grow-1 min-w-0">
                                                        <img src="{{ $project->customer->salespartner->image != '' ? asset('storage/salespartners/' . $project->customer->salespartner->image) : asset('assets/images/profile_av.png') }}"
                                                            alt="" class="rounded-circle flex-shrink-0"
                                                            style="width: 45px; height: 45px; object-fit: cover; border: 3px solid rgba(255,255,255,0.3);">
                                                        <div class="ms-3 min-w-0">
                                                            <h5 class="mb-0 fw-bold text-white text-truncate" style="max-width: 150px;"
                                                                title="{{ $project->display_name }}">{{ $project->name_without_label }}</h5>
                                                            <div class="project-site-line text-truncate" style="max-width: 150px;">{{ $project->site_line }}</div>
                                                        </div>
                                                    </div>
                                                    <div class="d-flex align-items-center ms-2 flex-shrink-0">
                                                        @if ($project->is_adu)
                                                            <span class="nc-badge" title="New Construction" aria-label="New Construction"><i class="icofont-under-construction-alt"></i></span>
                                                        @endif
                                                        <span class="days-badge">
                                                            @if (empty($project->pto_approval_date))
                                                                {{ now()->diffInDays(Carbon\Carbon::parse($project->customer->sold_date)) }}
                                                            @else
                                                                {{ Carbon\Carbon::parse($project->pto_approval_date)->diffInDays(Carbon\Carbon::parse($project->customer->sold_date)) }}
                                                            @endif
                                                            <small>d</small>
                                                        </span>
                                                        @if ($project->viewed_emails_count)
                                                            <i class="icofont-email text-white blink fs-5 ms-2"></i>
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="card-body"
                                                style="overflow-wrap: break-word; word-wrap: break-word;">
                                                {{-- <div class="info-row d-flex justify-content-between align-items-center">
                                                <span class="info-label"><i class="icofont-code-alt me-2"></i>Project
                                                    Code</span>
                                                <span
                                                    class="info-value text-success text-truncate ms-2">{{ $project->code }}</span>
                                            </div>
                                            <div class="info-row d-flex justify-content-between align-items-center">
                                                <span class="info-label"><i class="icofont-ui-user me-2"></i>Sales
                                                    Partner</span>
                                                <span
                                                    class="info-value text-success text-truncate ms-2">{{ $project->customer->salespartner->name }}</span>
                                            </div> --}}
                                                <div
                                                    class="info-row d-flex justify-content-between align-items-center">
                                                    <span class="info-label"><i
                                                            class="icofont-ui-user me-2"></i>Finance</span>
                                                    <span
                                                        class="info-value text-success text-truncate ms-2">{{ $project->customer->finances->finance->name }}</span>
                                                </div>
                                                <div
                                                    class="info-row d-flex justify-content-between align-items-center">
                                                    <span class="info-label"><i
                                                            class="icofont-sand-clock me-2"></i>Status</span>
                                                    <span
                                                        class="badge bg-danger text-truncate ms-2">{{ $project->assignedPerson[0]->status }}</span>
                                                </div>
                                                <div
                                                    class="info-row d-flex justify-content-between align-items-center">
                                                    <span class="info-label"><i
                                                            class="icofont-group-students me-2"></i>Assigned
                                                        To</span>
                                                    <span
                                                        class="info-value text-truncate ms-2">{{ $project->assignedPerson[0]->employee->name }}</span>
                                                </div>
                                                <div
                                                    class="info-row d-flex justify-content-between align-items-center">
                                                    <span class="info-label"><i
                                                            class="icofont-check-circled me-2"></i>Acceptance</span>
                                                    <span
                                                        class="badge {{ $acceptanceStatus == 'Not Initiated' ? 'badge-not-initiated' : 'bg-' . ($acceptanceClass == 'text-success' ? 'success' : ($acceptanceClass == 'text-warning' ? 'warning' : 'secondary')) }} text-truncate ms-2">{{ $acceptanceStatus }}</span>
                                                </div>
                                                <div class="mt-3">
                                                    <div
                                                        class="d-flex justify-content-between align-items-center mb-2">
                                                        <span class="info-label">Progress</span>
                                                        <span class="fw-bold"
                                                            style="color: #2c3e50;">{{ ($project->department_id / 8) * 100 }}%</span>
                                                    </div>
                                                    <div class="progress progress-modern">
                                                        <div class="progress-bar" role="progressbar"
                                                            style="width: {{ ($project->department_id / 8) * 100 }}%;"
                                                            aria-valuenow="{{ ($project->department_id / 8) * 100 }}"
                                                            aria-valuemin="0" aria-valuemax="100"></div>
                                                    </div>
                                                </div>

                                                @if (!empty($project->notes) && $project->notes->assign_to_notes != '')
                                                    <div class="notes-section">
                                                        <i
                                                            class="icofont-ui-note me-2"></i>{{ $project->notes->assign_to_notes }}
                                                    </div>
                                                @endif

                                            </div>
                                        </div>
                                    </a>
                                @endif
                            @endforeach
                        @else
                            <div class="col-xxl-12 col-xl-12 col-lg-12 col-md-12 col-sm-12 ">
                                <div class="card">
                                    <div class="card-body">
                                        <h5>No Records found</h5>
                                    </div>
                                </div>
                            </div>
                        @endif
                    @endif
                </div>
            </div>
        @endforeach
    @endif
</div>
<!-- Create task-->
<div class="modal fade" id="createtask" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-md modal-dialog-scrollable">
        <div class="modal-content">
            <input type="hidden" id="department_id" />
            <input type="hidden" id="project_id" />
            <div class="modal-header">
                <h5 class="modal-title  fw-bold" id="createprojectlLabel"> Assign Task</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Project Name</label>
                    <select id="employee" class="form-select select2" aria-label="Default select Project Category">
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnAssignTask" disabled>Done</button>
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Cancel</button>
            </div>
        </div>
    </div>
</div>

<script>
    function assignTask(departmentId, projectId) {
        $("#createtask").modal("show");
        $("#department_id").val(departmentId)
        $("#project_id").val(projectId)
        getDepartmentEmployees(departmentId)
    }

    function getDepartmentEmployees(departmentId) {
        $.ajax({
            url: "{{ route('get.employee.department') }}",
            method: "POST",
            data: {
                "_token": "{{ csrf_token() }}",
                id: departmentId
            },
            success: function(response) {
                $('#employee').empty();
                $('#employee').append($('<option value="">Select Employee</soption>'));
                $.each(response.employees, function(i, employee) {
                    $('#employee').append($('<option  value="' + employee.id + '">' + employee
                        .name + '</option>'));
                });
                $("#btnAssignTask").prop("disabled", false);
            }
        })
    }
    $("#btnAssignTask").click(function() {
        $.ajax({
            url: "{{ route('projects.assign') }}",
            method: "POST",
            data: {
                "_token": "{{ csrf_token() }}",
                department_id: $("#department_id").val(),
                project_id: $("#project_id").val(),
                employee_id: $("#employee").val(),
            },
            success: function(response) {
                $("#createtask").modal("hide");
                location.reload();
            }
        })
    });

    function filterPermitting(filter, subdeptId) {
        const container = document.querySelector('.subdept-' + subdeptId);
        const projects = container.querySelectorAll('.project-item');
        const noResultsMsg = document.getElementById('no-results-' + subdeptId);
        let visibleCount = 0;

        projects.forEach(project => {
            if (filter === 'all') {
                project.style.display = '';
                visibleCount++;
            } else if (filter === 'submitted') {
                if (project.dataset.submitted === 'yes') {
                    project.style.display = '';
                    visibleCount++;
                } else {
                    project.style.display = 'none';
                }
            } else if (filter === 'not_submitted') {
                if (project.dataset.submitted === 'no') {
                    project.style.display = '';
                    visibleCount++;
                } else {
                    project.style.display = 'none';
                }
            }
        });

        document.getElementById('count-' + subdeptId).textContent = visibleCount;
        noResultsMsg.style.display = visibleCount === 0 ? 'block' : 'none';
    }

    function filterPTO(filter, subdeptId) {
        const container = document.querySelector('.subdept-' + subdeptId);
        const projects = container.querySelectorAll('.project-item');
        const noResultsMsg = document.getElementById('no-results-' + subdeptId);
        let visibleCount = 0;

        projects.forEach(project => {
            if (filter === 'all') {
                project.style.display = '';
                visibleCount++;
            } else if (filter === 'submitted') {
                if (project.dataset.ptoSubmitted === 'yes') {
                    project.style.display = '';
                    visibleCount++;
                } else {
                    project.style.display = 'none';
                }
            } else if (filter === 'not_submitted') {
                if (project.dataset.ptoSubmitted === 'no') {
                    project.style.display = '';
                    visibleCount++;
                } else {
                    project.style.display = 'none';
                }
            }
        });

        document.getElementById('count-' + subdeptId).textContent = visibleCount;
        noResultsMsg.style.display = visibleCount === 0 ? 'block' : 'none';
    }

    function filterFinanceOption(filter, subdeptId) {
        const container = document.querySelector('.subdept-' + subdeptId);
        const projects = container.querySelectorAll('.project-item');
        const noResultsMsg = document.getElementById('no-results-' + subdeptId);
        let visibleCount = 0;

        projects.forEach(project => {
            if (filter === 'all') {
                project.style.display = '';
                visibleCount++;
            } else if (project.dataset.financeOption === filter) {
                project.style.display = '';
                visibleCount++;
            } else {
                project.style.display = 'none';
            }
        });

        document.getElementById('count-' + subdeptId).textContent = visibleCount;
        noResultsMsg.style.display = visibleCount === 0 ? 'block' : 'none';
    }
</script>
