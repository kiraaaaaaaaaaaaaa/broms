{{--
    <x-column-toggle for="users" />

    <table class="table" data-table-id="users" data-col-toggle>
        <th scope="col" data-col="name" data-col-required>Name</th>
        <th scope="col" data-col="position" data-col-priority="low">Position</th>
        <th scope="col" data-col="actions" data-col-required><span class="visually-hidden">Actions</span></th>

    A "Columns" button for the list toolbar that lets each person hide or
    show columns of the table with data-table-id="{for}". public/js/table-tools.js
    builds one checkbox per <th data-col> (the header text is the label;
    data-col-label overrides it). Columns with data-col-required are always
    shown. Columns with data-col-priority="low" start hidden on screens
    900px wide or less. Choices are kept in this browser per account
    (localStorage "bro360.cols.{userId}.{tableId}"), since office PCs are
    shared. "Show all columns" shows every column and keeps that choice
    (also on phones).

    The button stays hidden until the script has built the list, so
    without JavaScript every column simply shows.

    Props:
      for    string  data-table-id of the table (required)
      label  string  button text (default "Columns")
--}}
@props([
    'for',
    'label' => 'Columns',
])

@php
    $base = 'col-toggle-' . \Illuminate\Support\Str::slug($for);
@endphp

<div {{ $attributes->class(['col-toggle']) }} data-col-toggle-for="{{ $for }}" hidden>
    <button type="button" class="btn btn--secondary btn--sm col-toggle__button"
            id="{{ $base }}-button"
            aria-expanded="false"
            aria-controls="{{ $base }}-panel"
            data-col-toggle-button>
        <x-icon name="table-columns" /> {{ $label }}
        <span class="col-toggle__count" data-col-toggle-count></span>
    </button>

    <div class="col-toggle__panel" id="{{ $base }}-panel" data-col-toggle-panel hidden>
        <fieldset class="col-toggle__fieldset">
            <legend class="col-toggle__legend">Show these columns</legend>
            <div class="col-toggle__list" data-col-toggle-list></div>
        </fieldset>
        <div class="col-toggle__footer">
            <button type="button" class="btn btn--ghost btn--sm" data-col-toggle-reset>Show all columns</button>
            <button type="button" class="btn btn--secondary btn--sm" data-col-toggle-close>Done</button>
        </div>
        <p class="visually-hidden" role="status" aria-live="polite" data-col-toggle-status></p>
    </div>
</div>
