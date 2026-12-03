<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * The quick tour (public/js/tour.js), built per user from what they can see.
 *
 * Targets are CSS selectors on the app shell: the sidebar links' data-tour
 * keys from Navigation (only items the user can see are listed), the topbar
 * controls (#globalSearch, #notificationToggle, #userMenuToggle and, on
 * phones, #sidebarToggle) and the page's <x-page-header>. Pages add their
 * own steps with markup, picked up by tour.js in page order after the page
 * header step:
 *
 *   <div data-tour-step data-tour-title="Your tabs" data-tour-text="…">
 *
 * Each step: id, title, text, targets (selectors, the first visible one is
 * used; empty = a centred message) and media (all | desktop | mobile). The
 * sidebar is hidden on phones, so the per-link steps are desktop-only and
 * phones get one "Menu" step on #sidebarToggle instead. tour.js skips steps
 * whose target is hidden.
 *
 * Text is plain (rendered with textContent).
 *
 * Built by App\View\Composers\ShellComposer for signed-in users only; the
 * tour is marked done (finished or skipped) through the help.tour.complete
 * route (users.tour_completed_at, first date only); not recorded while
 * acting as another user.
 */
final class TourSteps
{
    /** Route names on which the tour starts by itself for a new account. */
    public const AUTO_START_ROUTES = ['dashboard', 'my-work.index'];

    /**
     * What the sidebar steps say, by Navigation item key. Items not listed
     * here (or not visible to the user) get no step of their own.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const NAV_TEXT = [
        'dashboard' => ['Overview', 'Your starting page: the numbers and lists that need your attention today.'],
        'my-work' => ['My Work', 'Everything that is yours to do: your own to-do list, tasks assigned to you and reviews waiting for you. A red or amber number means something needs you.'],
        'notifications' => ['Notifications', 'Every update sent to you: new assignments, returned work, reviews and documents.'],
        'paps' => ['Programs & projects (PAPs)', 'The office\'s programs, activities and projects, with their budget and progress.'],
        'activities' => ['Activities', 'Events and activities under each PAP: dates, place and the tasks that support them.'],
        'tasks' => ['All tasks', 'Every task you are allowed to see. Use the search and filters at the top of the list.'],
        'calendar' => ['Calendar', 'Activities, task due dates and office events such as holidays and meetings on a monthly calendar.'],
        'documents' => ['Documents', 'Incoming, outgoing and digital documents, and where each one is right now.'],
        'reports' => ['Reports', 'Ready-made reports you can view on screen, print or download.'],
    ];

    /**
     * @param  Navigation  $navigation  the shell's instance, so the tour only
     *                                  points at sidebar links the user can see
     */
    public function __construct(
        private readonly User $user,
        private readonly Navigation $navigation,
        private readonly Request $request,
    ) {}

    /**
     * The tour config emitted as <script type="application/json"
     * id="tourConfig"> by layouts/app.
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return [
            'autoStart' => $this->shouldAutoStart(),
            'completeUrl' => Route::has('help.tour.complete') ? route('help.tour.complete') : null,
            'guideUrl' => Route::has('help.index') ? route('help.index') : null,
            'steps' => $this->steps(),
        ];
    }

    /**
     * Starts by itself once per account on the home pages, or whenever the
     * address asks for it (?tour=1, e.g. after "Show me the tour again").
     */
    public function shouldAutoStart(): bool
    {
        if ($this->request->query('tour') === '1') {
            return true;
        }

        return $this->user->tour_completed_at === null
            && $this->request->isMethod('GET')
            && $this->request->routeIs(...self::AUTO_START_ROUTES);
    }

    /**
     * The shell steps in order: welcome, the phone menu button, one step per
     * visible sidebar link (NAV_TEXT order), Settings when the user has any
     * Settings entry, then search, the bell, the page header, the account
     * menu and a closing step. Page-specific steps are added by tour.js.
     *
     * @return array<int, array{id: string, title: string, text: string, targets: array<int, string>, media: string}>
     */
    public function steps(): array
    {
        $firstName = trim(strtok(trim((string) $this->user->name), ' ') ?: '');
        $system = config('bro360.brand.short');

        // An account named after the system itself (e.g. the demo "BROMS
        // Administrator") would read "Welcome to BROMS, BROMS"; greet without a name.
        if (strcasecmp($firstName, (string) $system) === 0) {
            $firstName = '';
        }
        $items = $this->navigation->items();

        $steps = [
            $this->step(
                'welcome',
                $firstName !== '' ? "Welcome to {$system}, {$firstName}" : "Welcome to {$system}",
                'This short tour shows where things are. It takes about a minute. Use Next and Back to move, or Skip tour to close it. You can take it again any time from your account menu.',
            ),
        ];

        // Phones: the sidebar is behind the menu button.
        $menuLabels = [];
        foreach (self::NAV_TEXT as $key => [$label]) {
            if (isset($items[$key])) {
                $menuLabels[] = $label;
            }
        }

        if ($menuLabels !== []) {
            $steps[] = $this->step(
                'menu',
                'The menu',
                'Tap this button to open the menu. It takes you to '.$this->naturalList($menuLabels).'.',
                ['#sidebarToggle'],
                'mobile',
            );
        }

        foreach (self::NAV_TEXT as $key => [$title, $text]) {
            if (! isset($items[$key]) || empty($items[$key]['tour'])) {
                continue;
            }

            $steps[] = $this->step(
                'nav-'.$key,
                $title,
                $text,
                ['.sidebar [data-tour="'.$items[$key]['tour'].'"]'],
                'desktop',
            );
        }

        // Administrators: one step for the whole Settings section.
        if ($this->hasSettings()) {
            $steps[] = $this->step(
                'nav-settings',
                'Settings',
                'Set-up lists such as fiscal years, offices and divisions, task types and review workflows, and who can use BROMS (users, roles and permissions).'
                    .($this->user->can('system.manage') ? ' System mode (Demo or Production) and how control numbers look (Numbering) are here too.' : '')
                    .($this->user->can('calendar.manage') ? ' Office calendar lists the holidays, meetings and deadlines you add to the calendar.' : ''),
                ['.sidebar .nav-section--settings'],
                'desktop',
            );
        }

        $steps[] = $this->step(
            'search',
            'Search',
            'Type a control number, a PAP code or a few words of a title to find a task, PAP or document. Tip: press / on your keyboard to jump here.',
            ['#globalSearch', '.topbar-search-link'],
        );

        $steps[] = $this->step(
            'notifications-bell',
            'The bell',
            'A number on the bell means you have new notifications. Click it to see the latest ones.',
            ['#notificationToggle'],
        );

        $steps[] = $this->step(
            'page-header',
            'This page',
            'The page title tells you where you are. Buttons for this page, like Add or Print, are on its right.',
            ['#mainContent .x-page-header'],
        );

        $steps[] = $this->step(
            'account',
            'Your account',
            'Open this menu for your profile and password, the User\'s Guide, this tour, installing BROMS as an app, and to sign out.',
            ['#userMenuToggle'],
        );

        $steps[] = $this->step(
            'done',
            'You are all set',
            'That is the tour. If you get stuck, open the User\'s Guide from your account menu (top right). It explains each part of BROMS in plain words.',
        );

        return $steps;
    }

    /** Whether the resolved sidebar has a Settings section (it is dropped when every entry in it is hidden). */
    private function hasSettings(): bool
    {
        foreach ($this->navigation->sections() as $section) {
            if ($section['key'] === 'settings') {
                return $section['groups'] !== [] || $section['items'] !== [];
            }
        }

        return false;
    }

    /**
     * One tour step in the shape tour.js reads. $targets are CSS selectors
     * (first visible one wins; [] = centred message); $media is all, desktop
     * or mobile.
     *
     * @param  array<int, string>  $targets
     * @return array{id: string, title: string, text: string, targets: array<int, string>, media: string}
     */
    private function step(string $id, string $title, string $text, array $targets = [], string $media = 'all'): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'text' => $text,
            'targets' => array_values($targets),
            'media' => $media,
        ];
    }

    /**
     * Join labels as an English list for the phone menu step.
     *
     * @param  array<int, string>  $items  "A, B and C"
     */
    private function naturalList(array $items): string
    {
        if (count($items) < 2) {
            return implode('', $items);
        }

        $last = array_pop($items);

        return implode(', ', $items).' and '.$last;
    }
}
