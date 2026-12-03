{{-- One sticky note. $note, $mw --}}
@php
    $color = in_array($note->color, \App\Models\PersonalTodo::COLORS, true) ? $note->color : 'manila';
@endphp
<li class="mw-note mw-note--{{ $color }} {{ $note->pinned ? 'is-pinned' : '' }}"
    data-kind="note"
    data-id="{{ $note->id }}"
    data-update-url="{{ route('my-work.items.update', $note->id) }}">

    <form method="POST" action="{{ route('my-work.items.update', $note->id) }}" class="mw-note__form" data-mw-note-form>
        @csrf
        @method('PATCH')

        <div class="mw-note__top">
            @if($note->pinned)
                <span class="mw-note__flag">Pinned</span>
            @endif
            <button type="submit"
                    name="pinned"
                    value="{{ $note->pinned ? '0' : '1' }}"
                    id="mw-pin-{{ $note->id }}"
                    class="mw-icon-btn mw-note__pin"
                    data-mw-pin
                    aria-pressed="{{ $note->pinned ? 'true' : 'false' }}"
                    aria-label="{{ $note->pinned ? 'Unpin note' : 'Pin note to the top' }}"
                    title="{{ $note->pinned ? 'Unpin' : 'Pin' }}">
                <x-icon concept="pin" />
            </button>
        </div>

        <label for="mw-note-body-{{ $note->id }}" class="mw-sr">Note text</label>
        <textarea id="mw-note-body-{{ $note->id }}"
                  name="body"
                  class="mw-note__body"
                  rows="4"
                  maxlength="500"
                  required
                  data-mw-note-body>{{ $note->body }}</textarea>

        <div class="mw-note__chips">
            @include('my-work.partials.link-chips', ['item' => $note])
            @include('my-work.partials.due', ['due' => $note->due_date])
        </div>

        <div class="mw-note__tools">
            <div class="mw-swatches" role="group" aria-label="Note color">
                @foreach($mw['colors'] as $key => $label)
                    <button type="submit"
                            name="color"
                            value="{{ $key }}"
                            class="mw-swatch mw-swatch--{{ $key }}"
                            data-mw-color="{{ $key }}"
                            aria-pressed="{{ $color === $key ? 'true' : 'false' }}"
                            aria-label="{{ $label }}"
                            title="{{ $label }}"></button>
                @endforeach
            </div>

            <details class="mw-note__link">
                <summary class="mw-link-btn" id="mw-link-{{ $note->id }}">Link</summary>
                <div class="mw-note__link-menu">
                    <label for="mw-note-task-{{ $note->id }}">Task</label>
                    <select id="mw-note-task-{{ $note->id }}" name="task_id" data-mw-link-field data-searchable>
                        <option value="">None</option>
                        @foreach($mw['linkTasks'] as $option)
                            <option value="{{ $option['id'] }}" @selected((int) $note->task_id === $option['id'])>{{ $option['label'] }}</option>
                        @endforeach
                        @if($note->task_id && ! $mw['linkTasks']->contains('id', $note->task_id) && $note->task)
                            <option value="{{ $note->task_id }}" selected>{{ \App\Http\Controllers\MyWorkController::taskControlNo($note->task) }}</option>
                        @endif
                    </select>

                    <label for="mw-note-doc-{{ $note->id }}">Document</label>
                    <select id="mw-note-doc-{{ $note->id }}" name="document_id" data-mw-link-field data-searchable>
                        <option value="">None</option>
                        @foreach($mw['linkDocuments'] as $option)
                            <option value="{{ $option['id'] }}" @selected((int) $note->document_id === $option['id'])>{{ $option['label'] }}</option>
                        @endforeach
                        @if($note->document_id && ! $mw['linkDocuments']->contains('id', $note->document_id) && $note->document)
                            <option value="{{ $note->document_id }}" selected>{{ \App\Http\Controllers\MyWorkController::documentControlNo($note->document) }}</option>
                        @endif
                    </select>
                </div>
            </details>

            <button type="submit" class="mw-link-btn mw-nojs">Save</button>
        </div>
    </form>

    <div class="mw-note__foot">
        <span class="mw-note__label">Personal note. Not part of the official record.</span>
        <span class="mw-note__saved" data-mw-saved aria-live="polite">Updated {{ $note->updated_at?->diffForHumans() }}</span>
        <form method="POST" action="{{ route('my-work.items.destroy', $note->id) }}" class="mw-inline-form" data-mw-delete>
            @csrf
            @method('DELETE')
            <button type="submit" class="mw-icon-btn" aria-label="Delete note" title="Delete">
                <x-icon concept="delete" />
            </button>
        </form>
    </div>
</li>
