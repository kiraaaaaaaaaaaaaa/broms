@extends('errors.layout')

@section('code', '403')
@section('title', 'You do not have access to this page')

@section('content')
    <p>Your role does not include the permission this page needs. If you need it for your work, ask your System Administrator.</p>
@endsection
