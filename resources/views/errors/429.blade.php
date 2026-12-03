@extends('errors.layout')

@section('code', '429')
@section('title', 'Too many requests')

@section('content')
    <p>Too many requests came in a short time. Wait a minute, then try again.</p>
@endsection
