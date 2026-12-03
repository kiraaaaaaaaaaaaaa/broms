@extends('layouts.app')

@section('title', 'Google Drive')
@section('page-title', 'Google Drive')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endpush

@section('content')
<div class="admin-page">

    <x-page-header title="Attachment storage"
                   description="BROMS keeps task attachments in one central Google Drive folder.">
        <x-slot:meta>
            @if($connection)
                <x-status kind="state" status="Active" label="Connected" />
            @else
                <x-status kind="state" status="Inactive" label="Not connected" />
            @endif
        </x-slot:meta>
        <x-slot:actions>
            @if($connection)
                {{-- Reconnecting replaces the connected account: ask first. --}}
                <a href="{{ route('google.drive.connect') }}" class="btn btn--secondary"
                   data-confirm
                   data-confirm-tone="warning"
                   data-confirm-title="Reconnect Google Drive?"
                   data-confirm-text="You will sign in with Google again. If you choose a different Google account, new attachments are stored in that account's Drive. Files already uploaded stay where they are."
                   data-confirm-button="Continue to Google">
                    <x-icon concept="google-drive" /> Reconnect Google Drive
                </a>
            @else
                <a href="{{ route('google.drive.connect') }}" class="btn btn--primary">
                    <x-icon concept="google-drive" /> Connect Google Drive
                </a>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if($connection)
        <x-panel title="Google account">
            <dl class="detail-list">
                <dt>Email</dt>
                <dd>{{ $connection->google_email ?: '—' }}</dd>
                <dt>Connected</dt>
                <dd>{{ $connection->connected_at?->displayTime() ?? '—' }}</dd>
            </dl>
        </x-panel>

        <x-panel title="BROMS storage folder" :variant="$connection->root_folder_id ? null : 'action'"
                 :description="$connection->root_folder_id ? 'Attachments are filed in sub-folders of this folder.' : 'Create the folder once so attachments have somewhere to go.'">
            @if($connection->root_folder_id)
                <dl class="detail-list">
                    <dt>Folder ID</dt>
                    <dd><x-control-no :value="$connection->root_folder_id" label="Folder ID" /></dd>
                </dl>
                <x-slot:footer>
                    <a href="https://drive.google.com/drive/folders/{{ rawurlencode($connection->root_folder_id) }}" target="_blank" rel="noopener noreferrer" class="btn btn--secondary btn--sm">
                        <x-icon concept="external" /> Open folder in Google Drive<span class="visually-hidden"> (opens in a new tab)</span>
                    </a>
                </x-slot:footer>
            @else
                <form method="POST" action="{{ route('google.drive.folders.root.create') }}" class="inline-form"
                      data-confirm
                      data-confirm-tone="question"
                      data-confirm-title="Create the BROMS folder?"
                      data-confirm-text="A folder named BROMS is created in the connected Google Drive. If the account already has a BROMS folder, or a BRO360 folder from before the system was renamed, that folder is used instead. Attachments are filed in sub-folders of it."
                      data-confirm-button="Create folder">
                    @csrf
                    <button type="submit" class="btn btn--primary"><x-icon concept="add" /> Create BROMS folder</button>
                </form>
            @endif
        </x-panel>
    @else
        <x-empty icon="google-drive"
                 title="Google Drive is not connected"
                 body="Connect the BRO records Google account so task attachments can be stored. You will be asked to sign in with Google." />
    @endif
</div>
@endsection
