{{-- Notes view: flat paper notes in four muted tints. --}}
@if($mw['notes']->isEmpty())
    <div class="mw-empty">
        <p class="mw-empty__title">No notes yet.</p>
        <p>Notes are for reminders and scratch work: a phone number, a figure to check, what a reviewer said in the hallway. Link a note to a task or document so it shows the control number.</p>
    </div>
@else
    <ul class="mw-notes">
        @foreach($mw['notes'] as $note)
            @include('my-work.partials.note', ['note' => $note, 'mw' => $mw])
        @endforeach
    </ul>
@endif
