@if ($list->isEmpty())
    <p class="g-empty">No files.</p>
@else
    <ul class="g-files">
        @foreach ($list as $file)
            <li>
                <a href="{{ route('guest.project.file', ['token' => $token, 'file' => $file->id]) }}" target="_blank" rel="noopener noreferrer">
                    <i class="icofont-file-document"></i> {{ $file->header_text ?: $file->filename }}
                </a>
                <span>{{ optional($file->created_at)->format('M j, Y') }}</span>
            </li>
        @endforeach
    </ul>
@endif
