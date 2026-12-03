{{-- 403 from the "not-impersonating" middleware (App\Http\Middleware\NotImpersonating). --}}
@extends('errors.layout')

@section('code', '403')
@section('title', 'Turned off while acting as another user')

@section('content')
    <p>{{ $message ?? 'You are acting as another user, so this is turned off. Return to your own account to do it.' }}</p>
@endsection

@section('primary')
    <form method="POST" action="{{ route('impersonate.stop') }}">
        @csrf
        <button type="submit" class="btn btn--primary"><x-icon concept="back" /> Return to my account</button>
    </form>
@endsection
