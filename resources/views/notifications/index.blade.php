@extends('layouts.app')

@use('App\Notifications\NotificationPresenter')

@php
    $isUnread = $filter === 'unread';
    // Switching All / Unread keeps the rows-per-page choice.
    $keep = $notifications->perPage() !== \App\Http\Controllers\Controller::DEFAULT_PER_PAGE
        ? ['per_page' => $notifications->perPage()]
        : [];
    $remarkLabels = [
        'document_returned' => 'Reason',
        'task_returned' => 'Remarks',
        'document_routed' => 'Remarks',
    ];
@endphp

@section('title', 'Notifications')
@section('page-title', 'Notifications')
@section('page-description', 'Task and document updates sent to you.')

@section('content')
<div class="ntf-page">

    <x-page-header
        :title="$isUnread ? 'Unread notifications' : 'All notifications'"
        description="Opening a notification marks it read.">
        <x-slot:meta>
            <ul class="page-meta">
                <li><strong>{{ $unreadCount }}</strong> unread</li>
                <li><strong>{{ $totalCount }}</strong> in total</li>
            </ul>
        </x-slot:meta>

        @if($unreadCount > 0 && ! \App\Services\Impersonation::isActive())
        <x-slot:actions>
            <form method="POST" action="{{ route('notifications.markAllAsRead') }}">
                @csrf
                @method('PATCH')
                <button type="submit" class="btn btn--secondary">
                    <x-icon concept="check" /> Mark all read
                </button>
            </form>
        </x-slot:actions>
        @endif
    </x-page-header>

    <x-push-control variant="panel" />

    <nav class="ntf-filter" aria-label="Filter notifications">
        <a href="{{ route('notifications.index', $keep) }}" class="ntf-filter__link {{ $isUnread ? '' : 'is-active' }}" @unless($isUnread) aria-current="page" @endunless>All</a>
        <a href="{{ route('notifications.index', ['filter' => 'unread'] + $keep) }}" class="ntf-filter__link {{ $isUnread ? 'is-active' : '' }}" @if($isUnread) aria-current="page" @endif>
            Unread
            @if($unreadCount > 0)
                <span class="count-badge" aria-hidden="true">{{ $unreadCount > 99 ? '99+' : $unreadCount }}</span>
                <span class="visually-hidden">({{ $unreadCount }})</span>
            @endif
        </a>
    </nav>

    @if($notifications->isEmpty())
        @if($isUnread)
            <x-empty icon="notifications"
                     title="No unread notifications"
                     body="You have opened or marked read everything sent to you."
                     :action="['label' => 'Show all notifications', 'href' => route('notifications.index')]" />
        @else
            <x-empty icon="notifications"
                     title="No notifications yet"
                     body="Task assignments, reviews, returns, overdue reminders and documents routed to you appear here." />
        @endif
    @else
        <ol class="ntf-list">
            @foreach($notifications as $notification)
                @php
                    $data = NotificationPresenter::data($notification);
                    $type = NotificationPresenter::type($notification);
                    $title = NotificationPresenter::title($notification);
                    $record = NotificationPresenter::record($notification);
                    $unread = $notification->read_at === null;
                @endphp
                <li class="ntf-item {{ $unread ? 'is-unread' : 'is-read' }}">
                    <div class="ntf-item__main">
                        <p class="ntf-item__title">
                            <a href="{{ route('notifications.open', $notification->id) }}">@if($unread)<span class="visually-hidden">Unread: </span>@endif{{ $title }}</a>
                            @if($unread)<span class="tag ntf-item__unread" aria-hidden="true">Unread</span>@endif
                        </p>

                        <p class="ntf-item__message">{{ NotificationPresenter::message($notification) }}</p>

                        @if($record && (filled($record['code']) || filled($record['title'])))
                            <p class="ntf-item__record">
                                <span class="ntf-item__kind">{{ $record['kind'] }}</span>
                                @if(filled($record['code']))
                                    <x-control-no :value="$record['code']" :copy="false" />
                                @endif
                                @if(filled($record['title']))
                                    <span class="ntf-item__record-title">{{ $record['title'] }}</span>
                                @endif
                            </p>
                        @endif

                        @if(filled($data['remarks'] ?? null))
                            <p class="ntf-item__remarks">
                                <span class="ntf-item__kind">{{ $remarkLabels[$type] ?? 'Remarks' }}</span>
                                {{ $data['remarks'] }}
                            </p>
                        @endif

                        <p class="ntf-item__time">
                            <time datetime="{{ $notification->created_at?->toIso8601String() }}" title="{{ $notification->created_at?->displayTime() }}">{{ $notification->created_at?->diffForHumans() }}</time>
                            <span aria-hidden="true">·</span>
                            <span>{{ $notification->created_at?->displayTime() }}</span>
                        </p>
                    </div>

                    @if($unread && ! \App\Services\Impersonation::isActive())
                        <form method="POST" action="{{ route('notifications.read', $notification->id) }}" class="ntf-item__action">
                            @csrf
                            @method('PATCH')
                            <button type="submit" class="btn btn--ghost btn--sm">
                                <x-icon concept="check" /> Mark read<span class="visually-hidden">: {{ $title }}</span>
                            </button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ol>

        <x-pagination :paginator="$notifications" label="notifications" />
    @endif
</div>
@endsection
