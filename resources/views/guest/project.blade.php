@extends('guest.layout')

@section('title', $project->project_name)

@section('content')
    {{-- Guest link page: read-only, no forms. Data from ProjectGuestLinkService::pageData. --}}
    <div class="g-head">
        <h1>{{ $project->project_name }} <span class="g-chip">#{{ $project->code }}</span></h1>
        <div class="g-meta">
            @if ($project->customer)
                {{ collect([$project->customer->street, $project->customer->city, trim(($project->customer->state ?? '') . ' ' . ($project->customer->zipcode ?? ''))])->filter(fn ($part) => trim((string) $part) !== '')->implode(', ') }}
            @endif
            @if ($project->department)
                <br>Current department: <strong>{{ $project->department->name }}</strong>
            @endif
        </div>
    </div>

    @if ($departments->isNotEmpty() || ! empty($groups))
        <nav class="g-nav">
            @foreach ($departments as $department)
                <a href="#department-{{ $department->id }}" @class(['is-current' => $department->id == $project->department_id])>{{ $department->name }}</a>
            @endforeach
            @foreach ($groups as $title => $groupFiles)
                <a href="#group-{{ $loop->index }}">{{ $title }}</a>
            @endforeach
        </nav>
    @endif

    @forelse ($departments as $department)
        <section class="g-section" id="department-{{ $department->id }}">
            <h2><i class="icofont-briefcase"></i> {{ $department->name }}</h2>

            @if (! empty($fields[$department->id]))
                <h3>Details</h3>
                <div class="g-grid">
                    @foreach ($fields[$department->id] as $field)
                        <div class="g-field">
                            <small>{{ $field['label'] }}</small>
                            @if ($field['type'] === 'url' && \App\Services\ProjectGuestLinkService::safeUrl($field['value']))
                                <div><a href="{{ \App\Services\ProjectGuestLinkService::safeUrl($field['value']) }}" target="_blank" rel="noopener noreferrer">{{ $field['value'] }}</a></div>
                            @else
                                <div>{{ $field['value'] !== '' ? $field['value'] : '-' }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            <h3>Notes</h3>
            @forelse ($notes->get($department->id, collect()) as $note)
                <div class="g-note">
                    <div class="g-note-meta">{{ $note->user->name ?? 'Staff' }} &middot; {{ optional($note->created_at)->format('M j, Y g:i A') }}</div>
                    <div class="g-note-text">{{ $note->notes }}</div>
                </div>
            @empty
                <p class="g-empty">No notes.</p>
            @endforelse

            <h3>Files</h3>
            @include('guest.partials.files', ['list' => $files->get($department->id, collect())])
        </section>
    @empty
        <div class="g-section"><p class="g-empty">Nothing has been added to this project yet.</p></div>
    @endforelse

    @foreach ($groups as $title => $groupFiles)
        <section class="g-section" id="group-{{ $loop->index }}">
            <h2><i class="icofont-folder"></i> {{ $title }}</h2>
            @include('guest.partials.files', ['list' => $groupFiles])
        </section>
    @endforeach

    <div class="g-foot">
        Shared by Solen Energy. This link is for you only - please do not forward it.
        @if ($link->expires_at)
            It works until {{ $link->expires_at->format('M j, Y') }}.
        @endif
    </div>
@endsection
