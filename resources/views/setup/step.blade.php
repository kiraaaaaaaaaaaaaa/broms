{{-- Setup wizard (SetupWizardController::show). One step per page. --}}
@extends('setup.layout')

@section('title', 'Setup: ' . $meta['label'])

@section('content')
@php
    $keys = array_keys($steps);
    $currentIndex = array_search($step, $keys, true);
    $lockedFrom = $firstIncomplete ? array_search($firstIncomplete, $keys, true) : null;
@endphp

<nav aria-label="Setup progress">
    <ol class="setup-progress">
        @foreach($steps as $key => $item)
            @php
                $index = $loop->index;
                $isCurrent = $key === $step;
                $isDone = ! $isCurrent && $index < $currentIndex && ($complete[$key] ?? false);
                $isOpen = $lockedFrom === null || $index <= $lockedFrom;
            @endphp
            <li class="{{ $isCurrent ? 'is-current' : '' }} {{ $isDone ? 'is-done' : '' }}">
                <span class="setup-progress__label">
                    @if(! $isCurrent && $isOpen && $key !== 'done')
                        <a href="{{ route('setup.step', $key) }}">{{ $item['label'] }}</a>
                    @else
                        <span @if($isCurrent) aria-current="step" @endif>{{ $item['label'] }}</span>
                    @endif
                    <span class="visually-hidden">{{ $isDone ? '(done)' : ($isCurrent ? '(current step)' : '') }}</span>
                </span>
            </li>
        @endforeach
    </ol>
</nav>

<header>
    <p class="setup-step-count">Step {{ $number }} of {{ $total }}</p>
    <h1 class="setup-title">{{ $meta['title'] }}</h1>
    <p class="setup-intro">{{ $meta['intro'] }}</p>
</header>

<x-flash :summary="false" />

@include('setup.steps.' . $step)

<div class="setup-nav">
    @if($previous)
        <a href="{{ route('setup.step', $previous) }}" class="btn btn--ghost">
            <x-icon concept="previous" /> Back
        </a>
    @endif

    <div class="setup-nav__end">
        @if($step === 'done')
            <form method="POST" action="{{ route('setup.finish') }}">
                @csrf
                <button type="submit" class="btn btn--primary">
                    <x-icon concept="check" /> Finish and open BROMS
                </button>
            </form>
        @elseif($step === 'extras')
            <a href="{{ route('setup.step', $next) }}" class="btn btn--primary">
                Next: review <x-icon concept="next" />
            </a>
        @elseif($complete[$step] ?? false)
            <a href="{{ route('setup.step', $next) }}" class="btn btn--primary">
                Next: {{ $steps[$next]['label'] }} <x-icon concept="next" />
            </a>
        @else
            <p class="field-help" id="setupNextHint">
                @switch($step)
                    @case('sectors') Add at least one sector to continue. @break
                    @case('divisions') Add at least one division to continue. @break
                    @case('fiscal-year') Set an active fiscal year to continue. @break
                @endswitch
            </p>
        @endif
    </div>
</div>
@endsection
