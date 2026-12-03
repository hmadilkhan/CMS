{{-- A follow-up's notes in a dashboard table: two lines, with a toggle to read the rest in place. --}}
@once
<style>
    .followup-notes { min-width: 200px; max-width: 360px; }
    .followup-notes-text {
        white-space: pre-line;
        overflow-wrap: anywhere;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }
    .followup-notes.is-expanded .followup-notes-text { display: block; overflow: visible; }
    .followup-notes-toggle { font-size: .8rem; text-decoration: none; }
</style>
@endonce
@php($followUpNotes = trim((string) $notes))
<div class="followup-notes">
    <div class="followup-notes-text">{{ $followUpNotes }}</div>
    @if (\Illuminate\Support\Str::length($followUpNotes) > 80 || substr_count($followUpNotes, "\n") >= 2)
        <button type="button" class="btn btn-link p-0 followup-notes-toggle"
                aria-expanded="false"
                onclick="var box = this.closest('.followup-notes'); var open = box.classList.toggle('is-expanded'); this.textContent = open ? 'Show less' : 'Show more'; this.setAttribute('aria-expanded', open);">Show more</button>
    @endif
</div>
