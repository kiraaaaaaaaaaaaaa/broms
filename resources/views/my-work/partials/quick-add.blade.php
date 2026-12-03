{{-- Quick add: type, press Enter. $type (todo|note), $key (todo|board|notes), $placeholder --}}
<form method="POST" action="{{ route('my-work.items.store') }}" class="mw-add" data-mw-add>
    @csrf
    <input type="hidden" name="type" value="{{ $type }}">

    <label for="mw-add-{{ $key }}" class="mw-sr">{{ $type === 'note' ? 'New note' : 'New to-do' }}</label>
    <input type="text"
           id="mw-add-{{ $key }}"
           name="body"
           class="mw-add__input"
           maxlength="500"
           required
           autocomplete="off"
           placeholder="{{ $placeholder }}">

    <label for="mw-add-{{ $key }}-due" class="mw-add__due-label">Due</label>
    <input type="date" id="mw-add-{{ $key }}-due" name="due_date" class="mw-add__date">

    <button type="submit" class="mw-btn">Add</button>
</form>
