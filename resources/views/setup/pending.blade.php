{{-- Shown by EnsureSystemReady to people who cannot run the setup. --}}
@extends('setup.layout')

@section('title', 'BROMS is being set up')

@section('content')
<x-panel class="setup-pending">
    <h1 class="setup-title">BROMS is being set up</h1>
    <p class="setup-intro">
        Hello {{ $user->name }}. Your administrator is getting BROMS ready for real work.
        This usually takes a short while. Please come back later, or ask your System Administrator when it will be ready.
    </p>
</x-panel>
@endsection
