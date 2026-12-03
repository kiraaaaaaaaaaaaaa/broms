<!DOCTYPE html>
<html lang="en" data-theme="{{ $uiTheme ?? 'light' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    {{-- "[Acting as] " while an administrator acts as another user. --}}
    @hasSection('title')
    <title>{{ $actingAs ? '[Acting as] ' : '' }}@yield('title') | {{ config('bro360.brand.short') }}</title>
    @else
    <title>{{ $actingAs ? '[Acting as] ' : '' }}{{ config('bro360.brand.short') }}</title>
    @endif

    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Per-account browser settings (public/js/table-tools.js column choices). --}}
    <meta name="bro360-user" content="{{ $currentUser?->id }}">
    @include('partials.pwa-head')

    {{-- Device push notifications (public/js/push.js, handlers in public/sw.js).
         Manifest, theme colour and app icons come from partials/pwa-head. --}}
    <meta name="vapid-public-key" content="{{ config('webpush.vapid.public_key') }}">

    {{-- Self-hosted fonts and icons (public/vendor): the office LAN works
         offline. Fonts load before the core CSS. Icons are Font Awesome solid only
         (<x-icon>); the regular and brands sets are not shipped. --}}
    <link rel="stylesheet" href="{{ asset('vendor/public-sans/public-sans.css') }}?v={{ @filemtime(public_path('vendor/public-sans/public-sans.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/fontawesome.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/fontawesome.min.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/solid.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/solid.min.css')) }}">
    @include('partials.core-styles')
    <link rel="stylesheet" href="{{ asset('css/shell.css') }}?v={{ @filemtime(public_path('css/shell.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/table-tools.css') }}?v={{ @filemtime(public_path('css/table-tools.css')) }}">
    {{-- Confirmation dialogs + toasts (js/dialog.js), searchable dropdowns
         (self-hosted Tom Select, js/select.js). --}}
    <link rel="stylesheet" href="{{ asset('css/dialog.css') }}?v={{ @filemtime(public_path('css/dialog.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/tom-select/tom-select.default.min.css') }}?v={{ @filemtime(public_path('vendor/tom-select/tom-select.default.min.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/select.css') }}?v={{ @filemtime(public_path('css/select.css')) }}">
    {{-- Quick tour (js/tour.js). --}}
    <link rel="stylesheet" href="{{ asset('css/tour.css') }}?v={{ @filemtime(public_path('css/tour.css')) }}">
    @if(($systemMode ?? null) === 'demo')
    <link rel="stylesheet" href="{{ asset('css/system.css') }}?v={{ @filemtime(public_path('css/system.css')) }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/push.css') }}?v={{ @filemtime(public_path('css/push.css')) }}">
    {{-- "Act as" another user: banner, dialog, history (App\Services\Impersonation). --}}
    <link rel="stylesheet" href="{{ asset('css/impersonation.css') }}?v={{ @filemtime(public_path('css/impersonation.css')) }}">
    @if($actingAs)
    {{-- js/push.js and js/pwa.js stay quiet while acting. --}}
    <meta name="bro360-acting" content="1">
    @endif
    @stack('styles')
</head>

<body @if($actingAs) class="is-acting" @endif>

{{-- Shell data ($currentUser, $userContextLine, $unreadNotificationCount,
     $latestNotifications, $globalSearchValue, $navSections, $layoutFlash,
     $layoutFlashSummary…) comes from App\View\Composers\ShellComposer. --}}

    <a href="#mainContent" class="skip-link">Skip to main content</a>

    {{-- Fixed strip on every page while acting as another user. --}}
    @if($actingAs)
        @include('partials.acting-banner', ['acting' => $actingAs])
    @endif

    <div class="app-shell">

        {{-- SIDEBAR --}}
        @include('components.sidebar')

        <div class="sidebar-overlay" id="sidebarOverlay" aria-hidden="true"></div>

        <div class="main-area" id="mainArea">

            {{-- Settings > System mode is Demo: practice data only. --}}
            @if(($systemMode ?? null) === 'demo')
                <div class="demo-strip" role="note" aria-label="Demo mode">
                    <x-icon concept="warning" />
                    <span><strong>DEMO MODE</strong> <span class="demo-strip__text">Practice data only. Nothing here is real work.</span></span>
                    @if($canManageSystem ?? false)
                        <a href="{{ route('system.index') }}" class="demo-strip__link">System mode</a>
                    @endif
                </div>
            @endif

            {{-- TOP NAVIGATION --}}
            <header class="topbar">

                <div class="topbar-left">

                    <button type="button" class="icon-button mobile-menu" id="sidebarToggle" aria-label="Open navigation" aria-controls="appSidebar" aria-expanded="false">
                        <x-icon concept="menu" />
                    </button>

                    {{-- Module label only: the page's one <h1> is its
                         <x-page-header>, or the fallback header in <main>. --}}
                    <div class="topbar-title">
                        <p class="topbar-module">{{ $moduleLabel ?? $pageTitle }}</p>

                        @if($hasPageHeader && $pageDescription)
                        <p class="page-subheading">
                            @yield('page-description')
                        </p>
                        @endif
                    </div>

                </div>

                <div class="topbar-right">

                    {{-- GLOBAL SEARCH --}}
                    <form method="GET" action="{{ route('search.index') }}" class="topbar-search" role="search" aria-label="Search BROMS">
                        <label for="globalSearch" class="visually-hidden">Search BROMS</label>
                        <x-icon concept="search" class="topbar-search__icon" />
                        <input type="search"
                               id="globalSearch"
                               name="q"
                               value="{{ $globalSearchValue }}"
                               class="topbar-search__input input--bare"
                               placeholder="Search control no., PAP, title…"
                               maxlength="100"
                               autocomplete="off"
                               enterkeyhint="search"
                               aria-keyshortcuts="/"
                               title="Search control numbers, PAPs and titles (press / to jump here)">
                        <kbd class="topbar-search__key" aria-hidden="true">/</kbd>
                    </form>

                    <a href="{{ route('search.index') }}" class="icon-button topbar-search-link" aria-label="Search">
                        <x-icon concept="search" />
                    </a>

                    {{-- NOTIFICATIONS --}}
                    <div class="notification-wrapper" data-menu>

                        <button type="button"
                                class="icon-button notification-toggle"
                                id="notificationToggle"
                                data-menu-toggle
                                aria-expanded="false"
                                aria-controls="notificationDropdown"
                                aria-label="{{ $unreadNotificationCount > 0 ? 'Notifications, '.$unreadNotificationCount.' unread' : 'Notifications' }}">

                            <x-icon concept="notifications" />

                            @if($unreadNotificationCount > 0)
                            <span class="notification-badge" aria-hidden="true">
                                {{ $unreadNotificationCount > 99 ? '99+' : $unreadNotificationCount }}
                            </span>
                            @endif

                        </button>

                        <div class="notification-dropdown" id="notificationDropdown" data-menu-panel hidden>

                            <div class="notification-dropdown-header">
                                <h2 class="notification-dropdown-title">Notifications</h2>

                                @if($unreadNotificationCount > 0 && $actingAs)
                                <span>{{ $unreadNotificationCount }} unread</span>
                                @elseif($unreadNotificationCount > 0)
                                <form method="POST" action="{{ route('notifications.markAllAsRead') }}">
                                    @csrf
                                    @method('PATCH')

                                    <button type="submit" class="notification-mark-all">
                                        Mark all as read
                                    </button>
                                </form>
                                @else
                                <span>All caught up</span>
                                @endif
                            </div>

                            <div class="notification-dropdown-list">

                                @forelse($latestNotifications as $notification)

                                @php
                                $data = $notification->data ?? [];
                                @endphp

                                <a href="{{ route('notifications.open', $notification->id) }}" class="notification-item {{ $notification->read_at ? '' : 'unread' }}" @if($loop->first) data-menu-initial @endif>

                                    <div class="notification-item-title">
                                        @unless($notification->read_at)
                                        <span class="visually-hidden">Unread: </span>
                                        @endunless
                                        {{ $data['title'] ?? $data['task_title'] ?? 'Notification' }}
                                    </div>

                                    <div class="notification-item-message">
                                        {{ \App\Notifications\NotificationPresenter::message($notification) }}
                                    </div>

                                    <div class="notification-item-date">
                                        <time datetime="{{ $notification->created_at->toIso8601String() }}" title="{{ $notification->created_at->displayTime() }}">{{ $notification->created_at->diffForHumans() }}</time>
                                    </div>

                                </a>

                                @empty

                                <div class="notification-empty">
                                    No notifications yet.
                                </div>

                                @endforelse

                            </div>

                            {{-- Device notifications are never turned on for the
                                 person while an administrator acts as them. --}}
                            @unless($actingAs)
                            <x-push-control variant="compact" />
                            @endunless

                            <a href="{{ route('notifications.index') }}" class="notification-view-all" @if($latestNotifications->isEmpty()) data-menu-initial @endif>
                                View all notifications
                            </a>

                        </div>

                    </div>

                    {{-- USER MENU --}}
                    <div class="user-menu" data-menu>

                        <button type="button"
                                class="user-menu__toggle"
                                id="userMenuToggle"
                                data-menu-toggle
                                aria-expanded="false"
                                aria-controls="userMenu"
                                aria-label="Account menu for {{ $userDisplayName }}">
                            <span class="avatar" aria-hidden="true">{{ $userInitial }}</span>
                            <span class="user-details" aria-hidden="true">
                                <span class="user-name">{{ $userDisplayName }}</span>
                                <span class="user-role" title="{{ $userContextLine }}">{{ $userContextLine }}</span>
                            </span>
                            <x-icon concept="expand" class="user-menu__caret" />
                        </button>

                        <div class="user-menu__panel" id="userMenu" data-menu-panel hidden>
                            <div class="user-menu__head">
                                <strong>{{ $userDisplayName }}</strong>
                                <span>{{ $userContextLine }}</span>
                            </div>

                            <ul class="user-menu__list">
                                @unless($actingAs)
                                <li>
                                    <a href="{{ route('profile.show') }}" class="user-menu__item" data-menu-initial @if(request()->routeIs('profile.*')) aria-current="page" @endif>
                                        <x-icon concept="profile" />
                                        <span>My profile</span>
                                    </a>
                                </li>
                                @endunless
                                @unless($actingAs)
                                <li>
                                    {{-- js/tour.js starts the tour on this page; without
                                         JavaScript the link opens the dashboard. --}}
                                    <a href="{{ route('dashboard', ['tour' => 1]) }}" class="user-menu__item" data-tour-start>
                                        <x-icon name="signs-post" />
                                        <span>Take the tour</span>
                                    </a>
                                </li>
                                @endunless
                                @if($canActAs)
                                <li>
                                    {{-- Opens partials/act-as-dialog. --}}
                                    <button type="button" class="user-menu__item" data-modal-open="act-as-dialog" data-act-as-open>
                                        <x-icon name="people-arrows" />
                                        <span>Act as…</span>
                                    </button>
                                </li>
                                @endif
                                <li>
                                    <a href="{{ route('help.index') }}" class="user-menu__item" @if(request()->routeIs('help.*')) aria-current="page" @endif>
                                        <x-icon name="book-open" />
                                        <span>User's Guide</span>
                                    </a>
                                </li>
                                <li>
                                    {{-- Light / dark theme (js/theme.js), saved to this
                                         account. Pressed = dark mode is on. While acting
                                         as someone else it only changes this browser
                                         (no data-theme-url), never their saved choice. --}}
                                    <button type="button"
                                            class="user-menu__item theme-toggle"
                                            data-theme-toggle
                                            @unless($actingAs) data-theme-url="{{ route('profile.theme') }}" @endunless
                                            aria-pressed="{{ ($uiTheme ?? 'light') === 'dark' ? 'true' : 'false' }}">
                                        <x-icon name="moon" class="theme-toggle__moon" />
                                        <x-icon name="sun" class="theme-toggle__sun" />
                                        <span>Dark mode</span>
                                        <span class="theme-toggle__switch" aria-hidden="true"></span>
                                    </button>
                                </li>
                                {{-- Shown by js/pwa.js when this browser can install
                                     BROMS, or links to the matching Help section. --}}
                                @unless($actingAs)
                                <li data-pwa-install hidden>
                                    <a href="{{ route('help.index') }}#install-the-app" class="user-menu__item" data-pwa-install-button>
                                        <x-icon name="mobile-screen-button" />
                                        <span data-pwa-install-label
                                              data-pwa-label-insecure="How to install BROMS"
                                              data-pwa-label-ios="How to install BROMS">Install BROMS app</span>
                                    </a>
                                </li>
                                @endunless
                                <li>
                                    @if($actingAs)
                                    {{-- While acting, signing out returns to the
                                         administrator's own account. --}}
                                    <form method="POST" action="{{ route('impersonate.stop') }}">
                                        @csrf
                                        <button type="submit" class="user-menu__item">
                                            <x-icon concept="sign-out" />
                                            <span>Return to my account</span>
                                        </button>
                                    </form>
                                    @else
                                    <form method="POST" data-logout-form action="{{ route('logout') }}">
                                        @csrf
                                        <button type="submit" class="user-menu__item">
                                            <x-icon concept="sign-out" />
                                            <span>Sign out</span>
                                        </button>
                                    </form>
                                    @endif
                                </li>
                            </ul>
                        </div>

                    </div>
                </div>
            </header>

            {{-- PAGE CONTENT --}}
            <main class="content-area" id="mainContent" tabindex="-1">
                @if($layoutFlash)
                    <x-flash :summary="$layoutFlashSummary" />
                @endif

                {{-- Pages without their own <x-page-header> (dashboards, My
                     Work, report results) get one here, so every page has
                     exactly one <h1>. --}}
                @unless($hasPageHeader)
                    <x-page-header class="x-page-header--fallback"
                                   :title="$pageTitle"
                                   :description="$pageDescription" />
                @endunless

                @yield('content')
            </main>

        </div>
    </div>

    {{-- "Act as…" (user menu, Users list): pick a role, then a person. --}}
    @if($canActAs)
        @include('partials.act-as-dialog')
    @endif

    <script>
    (function () {
        var body = document.body;
        var sidebar = document.getElementById('appSidebar');
        var overlay = document.getElementById('sidebarOverlay');
        var toggle = document.getElementById('sidebarToggle');
        var closeButton = document.getElementById('sidebarClose');
        var mainArea = document.getElementById('mainArea');
        var searchInput = document.getElementById('globalSearch');
        var searchUrl = @json(route('search.index'));
        var mobile = window.matchMedia('(max-width: 900px)');

        function visible(el) {
            return el.getClientRects().length > 0;
        }

        function focusables(container) {
            var selector = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

            return Array.prototype.filter.call(container.querySelectorAll(selector), visible);
        }

        /* ---------- Mobile sidebar ---------- */

        function sidebarOpen() {
            return !!sidebar && sidebar.classList.contains('open');
        }

        function setMainInert(on) {
            if (!mainArea) return;
            if (on) {
                mainArea.setAttribute('inert', '');
            } else {
                mainArea.removeAttribute('inert');
            }
        }

        function openSidebar() {
            if (!sidebar) return;

            sidebar.classList.add('open');
            overlay.classList.add('show');
            body.classList.add('sidebar-locked');
            setMainInert(true);
            toggle.setAttribute('aria-expanded', 'true');
            toggle.setAttribute('aria-label', 'Close navigation');

            (closeButton || focusables(sidebar)[0] || sidebar).focus();
        }

        function closeSidebar(returnFocus) {
            if (!sidebarOpen()) return;

            sidebar.classList.remove('open');
            overlay.classList.remove('show');
            body.classList.remove('sidebar-locked');
            setMainInert(false);
            toggle.setAttribute('aria-expanded', 'false');
            toggle.setAttribute('aria-label', 'Open navigation');

            if (returnFocus) toggle.focus();
        }

        if (toggle) {
            toggle.addEventListener('click', function () {
                if (sidebarOpen()) {
                    closeSidebar(true);
                } else {
                    openSidebar();
                }
            });
        }

        if (closeButton) {
            closeButton.addEventListener('click', function () { closeSidebar(true); });
        }

        if (overlay) {
            overlay.addEventListener('click', function () { closeSidebar(true); });
        }

        // Back to desktop width: the sidebar is a normal column again.
        var onBreakpoint = function (event) {
            if (!event.matches) closeSidebar(false);
        };
        if (mobile.addEventListener) {
            mobile.addEventListener('change', onBreakpoint);
        } else if (mobile.addListener) {
            mobile.addListener(onBreakpoint);
        }

        /* ---------- Topbar menus (notifications, user menu) ---------- */

        var menus = Array.prototype.map.call(document.querySelectorAll('[data-menu]'), function (wrapper) {
            return {
                wrapper: wrapper,
                toggle: wrapper.querySelector('[data-menu-toggle]'),
                panel: wrapper.querySelector('[data-menu-panel]')
            };
        }).filter(function (menu) { return menu.toggle && menu.panel; });

        function isOpen(menu) {
            return !menu.panel.hidden;
        }

        function setMenu(menu, open, returnFocus) {
            menu.panel.hidden = !open;
            menu.panel.classList.toggle('show', open);
            menu.toggle.setAttribute('aria-expanded', open ? 'true' : 'false');

            if (open) {
                var first = menu.panel.querySelector('[data-menu-initial]') || focusables(menu.panel)[0];
                if (first) first.focus();
            } else if (returnFocus) {
                menu.toggle.focus();
            }
        }

        menus.forEach(function (menu) {
            menu.toggle.addEventListener('click', function () {
                var open = !isOpen(menu);

                menus.forEach(function (other) {
                    if (other !== menu && isOpen(other)) setMenu(other, false, false);
                });

                setMenu(menu, open, !open);
            });

            // Tabbing out of a menu closes it.
            menu.wrapper.addEventListener('focusout', function (event) {
                if (isOpen(menu) && event.relatedTarget && !menu.wrapper.contains(event.relatedTarget)) {
                    setMenu(menu, false, false);
                }
            });
        });

        document.addEventListener('click', function (event) {
            menus.forEach(function (menu) {
                if (isOpen(menu) && !menu.wrapper.contains(event.target)) {
                    setMenu(menu, false, false);
                }
            });
        });

        /* ---------- Keyboard: Esc, focus trap, "/" for search ---------- */

        function isTyping(target) {
            return target && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName));
        }

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                var openMenu = menus.filter(isOpen)[0];

                if (openMenu) {
                    setMenu(openMenu, false, true);
                    return;
                }

                if (sidebarOpen()) {
                    closeSidebar(true);
                }

                return;
            }

            if (event.key === 'Tab' && sidebarOpen() && mobile.matches) {
                var items = focusables(sidebar);
                if (!items.length) return;

                var first = items[0];
                var last = items[items.length - 1];

                if (event.shiftKey && (document.activeElement === first || !sidebar.contains(document.activeElement))) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && (document.activeElement === last || !sidebar.contains(document.activeElement))) {
                    event.preventDefault();
                    first.focus();
                }

                return;
            }

            if (event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey
                && !isTyping(event.target) && !document.querySelector('dialog[open]')) {
                event.preventDefault();

                if (searchInput && visible(searchInput)) {
                    searchInput.focus();
                    searchInput.select();
                } else {
                    window.location.href = searchUrl;
                }
            }
        });
    })();
    </script>

    <script src="{{ asset('js/push.js') }}?v={{ @filemtime(public_path('js/push.js')) }}" defer></script>
    @include('partials.theme-script')

    {{-- Shared behaviour (self-hosted, no CDN): confirmation dialogs and
         toasts, list tables (rows per page, columns, client paging),
         searchable dropdowns. Without them every form still works. --}}
    <script src="{{ asset('js/dialog.js') }}?v={{ @filemtime(public_path('js/dialog.js')) }}" defer></script>
    <script src="{{ asset('js/table-tools.js') }}?v={{ @filemtime(public_path('js/table-tools.js')) }}" defer></script>
    <script src="{{ asset('vendor/tom-select/tom-select.complete.min.js') }}?v={{ @filemtime(public_path('vendor/tom-select/tom-select.complete.min.js')) }}" defer></script>
    <script src="{{ asset('js/select.js') }}?v={{ @filemtime(public_path('js/select.js')) }}" defer></script>
    @if($canActAs)
    <script src="{{ asset('js/act-as.js') }}?v={{ @filemtime(public_path('js/act-as.js')) }}" defer></script>
    @endif

    {{-- Quick tour: this user's steps (App\Support\TourSteps, from
         ShellComposer). Never printed for guests. --}}
    @if(! empty($tourConfig))
    <script type="application/json" id="tourConfig">@json($tourConfig)</script>
    <script src="{{ asset('js/tour.js') }}?v={{ @filemtime(public_path('js/tour.js')) }}" defer></script>
    @endif

    @stack('scripts')

</body>
</html>
