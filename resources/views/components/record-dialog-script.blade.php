{{--
    <x-record-dialog-script />

    Loads public/js/record-dialog.js, which fills a shared Edit dialog
    (<x-modal> with <form data-record-form>) from the row button that opened
    it ([data-modal-open][data-record][data-action]). See the file header for
    the markup contract. Rendered once per page however often it is used.
--}}
@once
<script src="{{ asset('js/record-dialog.js') }}?v={{ @filemtime(public_path('js/record-dialog.js')) }}" defer></script>
@endonce
