@extends('layouts.app')

@section('title', 'My Work')
@section('page-title', 'My Work')

@section('content')
    @include('my-work.partials.header', ['mw' => $mw])
    @include('my-work.partials.tabs', ['current' => 'list'])
    @include('my-work.partials.shell', ['mw' => $mw])
@endsection
