@extends('layouts.app')

@section('title', "User's Guide")

{{--
    The User's Guide (HelpController@index). Plain language, one section per
    part of BROMS. Sections about screens the user cannot open are left out
    ($show uses the same rules as the sidebar, App\Support\Navigation). The
    table of contents is built from $guideSections so the two never drift.
    "Install the app" (#install-the-app, #install-desktop, #install-android,
    #install-ios, #install-trouble) is linked from js/pwa.js.
--}}

@push('styles')
<link rel="stylesheet" href="{{ asset('css/help.css') }}?v={{ @filemtime(public_path('css/help.css')) }}">
@endpush

@php
    $guideSections = array_values(array_filter([
        ['id' => 'getting-started', 'label' => 'Getting started', 'show' => true],
        ['id' => 'finding-things', 'label' => 'Finding things', 'show' => true],
        ['id' => 'my-work', 'label' => 'My Work', 'show' => true],
        ['id' => 'reviews', 'label' => 'Reviews', 'show' => $show['reviews']],
        ['id' => 'paps', 'label' => 'Programs & projects (PAPs)', 'show' => $show['paps']],
        ['id' => 'activities', 'label' => 'Activities', 'show' => $show['activities']],
        ['id' => 'tasks', 'label' => 'Tasks', 'show' => $show['tasks']],
        ['id' => 'detail-pages', 'label' => 'PAP, activity and task pages', 'show' => $show['detailPages']],
        ['id' => 'calendar', 'label' => 'Calendar', 'show' => $show['calendar']],
        ['id' => 'documents', 'label' => 'Documents', 'show' => $show['documents']],
        ['id' => 'reports', 'label' => 'Reports', 'show' => $show['reports']],
        ['id' => 'notifications', 'label' => 'Notifications', 'show' => true],
        ['id' => 'account', 'label' => 'Your account', 'show' => true],
        ['id' => 'dark-mode', 'label' => 'Dark mode', 'show' => true],
        ['id' => 'install-the-app', 'label' => 'Install the app', 'show' => true],
        ['id' => 'admin', 'label' => 'For administrators', 'show' => $show['admin']],
        ['id' => 'act-as', 'label' => 'Act as another user', 'show' => $show['actAs']],
        ['id' => 'faq', 'label' => 'Questions and answers', 'show' => true],
    ], fn (array $section): bool => $section['show']));
@endphp

@section('content')
<div class="help-page">

    <x-page-header title="User's Guide"
                   description="How to use BROMS, in plain words. Pick a topic on the left, or read from the top.">
        <x-slot:actions>
            <a href="{{ route('dashboard', ['tour' => 1]) }}" class="btn btn--secondary" data-tour-start>
                <x-icon name="signs-post" />
                <span>Take the quick tour</span>
            </a>
        </x-slot:actions>
    </x-page-header>

    <div class="help-layout">

        <nav class="help-toc" aria-labelledby="helpTocTitle">
            <h2 class="help-toc__title" id="helpTocTitle">On this page</h2>
            <ol>
                @foreach($guideSections as $guideSection)
                <li><a href="#{{ $guideSection['id'] }}">{{ $guideSection['label'] }}</a></li>
                @endforeach
            </ol>
        </nav>

        <div class="help-content">

            {{-- GETTING STARTED --}}
            <section class="help-section" id="getting-started" aria-labelledby="getting-started-title">
                <h2 id="getting-started-title">Getting started</h2>
                <p>{{ config('bro360.brand.short') }}, the {{ config('bro360.brand.name') }}, keeps the office's plans, tasks, reviews and documents in one place. Everyone sees only what their role allows.</p>
                <h3>The screen</h3>
                <ul>
                    <li><strong>The menu</strong> on the left takes you to each part of BROMS. On a phone, tap the <x-icon concept="menu" /> <strong>menu button</strong> at the top left to open it.</li>
                    <li><strong>The top bar</strong> has the search box, the <x-icon concept="notifications" /> bell for notifications, and your name, which opens your account menu.</li>
                    <li><strong>The page title</strong> tells you where you are. Buttons for the page, like <em>Add</em> or <em>Print</em>, are on its right.</li>
                </ul>
                <p>Want a quick look around? Choose <strong>Take the tour</strong> in your account menu (top right). It takes about a minute.</p>
            </section>

            {{-- FINDING THINGS --}}
            <section class="help-section" id="finding-things" aria-labelledby="finding-things-title">
                <h2 id="finding-things-title">Finding things</h2>
                <ul>
                    <li><strong>Search:</strong> type a control number (for example a task or document number), a PAP code or a few words of a title in the search box at the top. Press <kbd>/</kbd> on your keyboard to jump to it.</li>
                    <li><strong>Filters:</strong> most lists have a search box and filters above them. Choose what you want, then press <em>Apply</em>. <em>Clear</em> shows everything again.</li>
                    <li><strong>Rows per page:</strong> under each list you can show 5, 10 or 50 rows at a time, and move between pages.</li>
                    <li><strong>Columns:</strong> use the <em>Columns</em> button above a list to hide columns you do not need. BROMS remembers your choice on this computer.</li>
                    <li><strong>Drop-down lists:</strong> long lists let you type to find an item, for example a person's name.</li>
                </ul>
            </section>

            {{-- MY WORK --}}
            <section class="help-section" id="my-work" aria-labelledby="my-work-title">
                <h2 id="my-work-title">My Work</h2>
                <p><strong>My Work</strong> is your personal page. A red number next to it means work came back to you; an amber number means reviews are waiting for you.</p>
                <ul>
                    <li><strong>My list:</strong> your own to-dos and notes. Only you can see them, and they are not part of the official record.</li>
                    @if($show['myTasks'])
                    <li><strong>Assigned to me:</strong> official tasks given to you. Open a task to start it, upload your work and send it for review.</li>
                    @endif
                    @if($show['reviews'])
                    <li><strong>Waiting for my review:</strong> work other people sent to you for checking.</li>
                    @endif
                </ul>
                <p>A task <em>returned for revision</em> needs changes. Open it, read the remarks, fix the work and send it for review again.</p>
            </section>

            {{-- REVIEWS --}}
            @if($show['reviews'])
            <section class="help-section" id="reviews" aria-labelledby="reviews-title">
                <h2 id="reviews-title">Reviews</h2>
                <p>Some tasks pass through reviewers before they are complete, for example a Section Supervisor, then the Division Head.</p>
                <ol>
                    <li>Open <strong>My Work &rsaquo; Waiting for my review</strong>.</li>
                    <li>Open the task and check the files under <strong>Files &amp; documents</strong>. The <strong>Review</strong> tab shows every review step in order and where the task is now.</li>
                    <li>In the <strong>Next step</strong> bar near the top, choose <strong>Approve</strong> when the work is fine, or <strong>Return with remarks</strong> when something must change. (<strong>Mark as received</strong> only tells the assignee you have it.)</li>
                    <li>Type your <strong>Remarks</strong>. When you return a task, say what to change.</li>
                    <li>Press <strong>Approve</strong> (or <strong>Return to assignee</strong>) in the window. When every reviewer in your step is done, the task moves to the next step, or is completed after the last one.</li>
                </ol>
                <p>BROMS asks you to confirm before it completes or returns anything.</p>
            </section>
            @endif

            {{-- PAPS --}}
            @if($show['paps'])
            <section class="help-section" id="paps" aria-labelledby="paps-title">
                <h2 id="paps-title">Programs &amp; projects (PAPs)</h2>
                <p>A <strong>PAP</strong> is a program, activity or project of the office. Each PAP has a code, a responsible division and person, a budget, activities and tasks.</p>
                <ul>
                    <li>Open a PAP to see its progress, budget, activities, tasks and linked documents.</li>
                    <li>The budget shows what was allotted, obligated and paid out.</li>
                    <li><strong>PAP codes are given automatically</strong> when you save a new PAP (for example {{ \App\Services\IdGenerator::example(\App\Services\IdGenerator::PAP) }}). You do not need to type one. Only system administrators can change a code, by ticking <strong>Override automatic code</strong> on the PAP form.</li>
                </ul>
            </section>
            @endif

            {{-- ACTIVITIES --}}
            @if($show['activities'])
            <section class="help-section" id="activities" aria-labelledby="activities-title">
                <h2 id="activities-title">Activities</h2>
                <p>Activities are events or pieces of work under a PAP, such as a training or a tax caravan. Each one has dates, a place and the tasks that prepare for it.</p>
            </section>
            @endif

            {{-- TASKS --}}
            @if($show['tasks'])
            <section class="help-section" id="tasks" aria-labelledby="tasks-title">
                <h2 id="tasks-title">Tasks</h2>
                <p><strong>All tasks</strong> lists every task you are allowed to see. Each task has a control number, the people assigned to it, a due date and a status.</p>
                <ul>
                    <li><strong>Pending</strong>: not started yet. <strong>In progress</strong>: being worked on. <strong>For review</strong>: waiting for a reviewer. <strong>For revision</strong>: returned with remarks. <strong>Completed</strong>: done.</li>
                    <li>Overdue tasks are marked in red.</li>
                    <li>A task page opens with a summary (number, status, due date, people, progress) and a <strong>Next step</strong> bar that shows only what you can do now. Its sections are tabs: <strong>Overview</strong>, <strong>Files &amp; documents</strong>, <strong>Review</strong>, <strong>Comments</strong> and <strong>History</strong>. See <a href="#detail-pages">PAP, activity and task pages</a>.</li>
                </ul>

                @can('tasks.create')
                <h3 id="tasks-create">Create a task</h3>
                <ol>
                    <li>Press <strong>New task</strong> on the All tasks page, or on a PAP or activity page.</li>
                    <li>Under <strong>What kind of task?</strong> choose:
                        <ul>
                            <li><strong>General task</strong> for office or admin work that is not part of a PAP.</li>
                            <li><strong>PAP-based task</strong> for work that counts toward a PAP. Then choose the PAP and, if you like, one of its activities. Only PAPs you can see are listed.</li>
                        </ul>
                    </li>
                    <li>Choose the <strong>task type</strong>. BROMS shows its <strong>review workflow</strong>: who checks the work, and in what order (for example 1. Section Supervisor, 2. Division Head).</li>
                    <li>If the type has no workflow yet, choose one from the list. To make a new one, press <strong>Create a custom workflow</strong> (it opens in a new tab); when it is active, come back and press <strong>Refresh the list</strong>. Tick <strong>Use this workflow for all future &hellip; tasks</strong> to keep it for that type (only people who manage task types see this).</li>
                    <li>Under <strong>Assignment</strong>, type a name to find each person, then choose the <strong>primary assignee</strong>, who leads the task and sends it for review. Only active accounts are listed.</li>
                    <li>Save. The control number (for example {{ \App\Services\IdGenerator::example(\App\Services\IdGenerator::TASK) }}) is given automatically.</li>
                </ol>
                @endcan
                <p>To see only General tasks, choose <strong>General tasks (no PAP)</strong> in the PAP filter on the All tasks page.</p>
            </section>
            @endif

            {{-- PAP, ACTIVITY AND TASK PAGES (x-tabs, Next step bar, review steps) --}}
            @if($show['detailPages'])
            <section class="help-section" id="detail-pages" aria-labelledby="detail-pages-title">
                <h2 id="detail-pages-title">PAP, activity and task pages</h2>
                <p>When you open a PAP, an activity or a task, the page is laid out the same way each time:</p>
                <ul>
                    <li><strong>A summary at the top</strong> with the code or control number, the status, the dates, the people responsible and how far along it is. Press the <x-icon concept="copy" /> button next to a number to copy it, for example into a logbook or an email.</li>
                    <li><strong>Tabs</strong> under the summary, so you only see one part at a time. A number on a tab tells you how many items it holds, for example <em>Tasks (12)</em>.</li>
                    <li><strong>Print summary</strong> at the top right prints the main facts on paper.</li>
                </ul>

                <h3 id="detail-pages-tabs">Using the tabs</h3>
                <ul>
                    @if($show['paps'])
                    <li><strong>PAP:</strong> PAP information, Activities, Budget, Tasks, Linked documents and History.</li>
                    @endif
                    @if($show['activities'])
                    <li><strong>Activity:</strong> Details, Tasks, Documents and Timeline. The <strong>Documents</strong> tab is a checklist of the papers the activity needs (Concept Note, APF, Memo and PAR) and shows which ones are ready.</li>
                    @endif
                    <li><strong>Task:</strong> Overview, Files &amp; documents, Review, Comments and History. History is one list of everything that happened to the task, newest first. Some tabs appear only when you need them.</li>
                    <li>Click a tab to open it. With the keyboard, press <kbd>Tab</kbd> to reach the tabs, then the <kbd>&larr;</kbd> and <kbd>&rarr;</kbd> arrow keys to move between them. On a phone, swipe the row of tabs sideways to see them all.</li>
                    <li>BROMS remembers the tab you used last on each kind of page. A copied link opens the same tab for the person you send it to.</li>
                </ul>

                <h3 id="detail-pages-next-step">The Next step bar (tasks)</h3>
                <p>Near the top of a task, the <strong>Next step</strong> bar says what should happen now and shows <strong>only the buttons you may use</strong> at this moment. Depending on the task and your part in it, these can be <strong>Start task</strong>, <strong>Forward for review</strong>, <strong>Revise and resubmit</strong>, <strong>Approve</strong>, <strong>Return with remarks</strong>, <strong>Mark as received</strong> or <strong>Reassign</strong>. When nothing is waiting on you, the bar says so.</p>
                <ul>
                    <li>Every button asks you to confirm in a window first, so nothing happens by a single click.</li>
                    <li>On a phone, the bar stays at the bottom of the screen. Extra choices are under <strong>More actions</strong>.</li>
                    <li>Once a task is completed, the buttons to edit it, upload files or reassign it are no longer shown.</li>
                </ul>

                <h3 id="detail-pages-review">Review progress</h3>
                <p>The <strong>Review</strong> tab of a task shows every review step in order (for example Step 1: Section Supervisor, Step 2: Division Head), with the reviewers in each step, their dates and their remarks. Each step is marked:</p>
                <ul>
                    <li><strong>Done</strong>: the reviewers in this step have finished.</li>
                    <li><strong>Current step</strong>: the task is waiting here now.</li>
                    <li><strong>Returned for revision</strong>: a reviewer sent the task back with remarks.</li>
                    <li><strong>Not reached yet</strong>: this step comes later.</li>
                </ul>
            </section>
            @endif

            {{-- CALENDAR (office calendar entries: CalendarEvent, calendar.manage) --}}
            @if($show['calendar'])
            <section class="help-section" id="calendar" aria-labelledby="calendar-title">
                <h2 id="calendar-title">Calendar</h2>
                <p>The calendar shows activities and task due dates by month, week or list. Click an entry to open it.</p>

                <h3 id="calendar-office">Office calendar entries</h3>
                <p><strong>Office events</strong> such as holidays, meetings, deadlines, trainings and other events appear in soft colours: holidays red, meetings blue, deadlines orange, trainings purple, events green and other entries grey. Click one to see when and where it is, and any notes.</p>
                <ul>
                    <li>You see the entries meant for <strong>everyone</strong>, and those meant for <strong>your sector</strong> or <strong>your division</strong>.</li>
                    <li>Your home page may also list the next few office events, under <strong>Office calendar</strong>.</li>
                    <li>Use the <strong>Show</strong> switches above the calendar to hide or show activities, tasks or office events. Your choice is remembered on this device.</li>
                </ul>

                @can('calendar.manage')
                <h3 id="calendar-manage">Add, change or remove office events</h3>
                <p>You can manage office events because your role has the <em>calendar.manage</em> permission.</p>
                <ol>
                    <li>On the Calendar page, press <strong>Add calendar entry</strong>, or click a date on the calendar.</li>
                    <li>Type a <strong>Title</strong> and choose the <strong>Kind of entry</strong> (Holiday, Meeting, Deadline, Training, Event or Other). The colour follows the kind unless you choose another one.</li>
                    <li>Set the date. Tick <strong>All day</strong> for a holiday or a full-day event, or untick it and set the times. Add an end date for an entry that lasts several days.</li>
                    <li>Choose who sees it: <strong>Everyone</strong>, <strong>One sector</strong> or <strong>One division</strong>. Add a <strong>Place</strong> and <strong>Notes</strong> if you like, then save.</li>
                </ol>
                <ul>
                    <li><strong>To move an entry</strong>, drag it to another day. Drag its edge to make it longer or shorter.</li>
                    <li><strong>To change or delete an entry</strong>, click it and choose <strong>Edit</strong> or <strong>Delete</strong>. BROMS asks you to confirm before it deletes anything.</li>
                    <li>All entries are also listed under <strong>Settings &rsaquo; Setup &rsaquo; Office calendar</strong> (or press <strong>Office calendar entries</strong> on the Calendar page).</li>
                </ul>
                @endcan
            </section>
            @endif

            {{-- DOCUMENTS --}}
            @if($show['documents'])
            <section class="help-section" id="documents" aria-labelledby="documents-title">
                <h2 id="documents-title">Documents</h2>
                <p>The Documents page has three tabs: <strong>Incoming</strong> (letters received), <strong>Outgoing</strong> (letters sent) and <strong>Digital</strong> (files kept in BROMS).</p>
                <ul>
                    <li>Each document gets a control number. Print its routing slip to attach to the paper copy.</li>
                    <li>Routing shows where a document is now and who has acted on it.</li>
                    <li>A red number next to Documents in the menu means documents are overdue.</li>
                </ul>
            </section>
            @endif

            {{-- REPORTS --}}
            @if($show['reports'])
            <section class="help-section" id="reports" aria-labelledby="reports-title">
                <h2 id="reports-title">Reports</h2>
                <p>Choose a report, set the filters (for example the fiscal year or division) and view it on screen. You can print it or download it.</p>
            </section>
            @endif

            {{-- NOTIFICATIONS --}}
            <section class="help-section" id="notifications" aria-labelledby="notifications-title">
                <h2 id="notifications-title">Notifications</h2>
                <p>BROMS tells you when something needs you: a new assignment, a returned task, a review, or a document routed to you. A number on the <x-icon concept="notifications" /> bell shows how many are new. Click a notification to open the record it is about.</p>
            </section>

            {{-- ACCOUNT --}}
            <section class="help-section" id="account" aria-labelledby="account-title">
                <h2 id="account-title">Your account</h2>
                <ul>
                    <li>Open your name (top right), then <strong>My profile</strong>, to change your name, phone number or password.</li>
                    <li>Your email, role and office are set by the System Administrator. Ask them if something is wrong.</li>
                    <li><strong>On a shared computer</strong>, always choose <strong>Sign out</strong> in your account menu when you finish.</li>
                    <li>To see the quick tour again, choose <strong>Take the tour</strong> in your account menu, or <strong>Show me the tour again</strong> on your profile page.</li>
                    <li>To switch between the light and dark look, see <a href="#dark-mode">Dark mode</a>.</li>
                </ul>
            </section>

            {{-- DARK MODE (js/theme.js, ProfileController@theme) --}}
            <section class="help-section" id="dark-mode" aria-labelledby="dark-mode-title">
                <h2 id="dark-mode-title">Dark mode</h2>
                <p>BROMS normally uses a light look: dark text on white. <strong>Dark mode</strong> uses dark backgrounds with light text instead, which some people find easier on the eyes, for example in a dim room. Everything works the same in both looks.</p>
                <h3 id="dark-mode-switch">Switch it on or off</h3>
                <ul>
                    <li><strong>Quick way:</strong> open your name (top right) and choose <strong>Dark mode</strong>. Choose it again to go back to the light look.</li>
                    <li><strong>On your profile:</strong> open <strong>My profile</strong>, go to <strong>Appearance</strong>, pick <strong>Light</strong> or <strong>Dark</strong> and press <strong>Save theme</strong>.</li>
                </ul>
                <ul>
                    <li>Your choice is saved to <strong>your account</strong>, so it follows you to any computer or phone where you sign in. Other people keep their own choice.</li>
                    <li>BROMS starts in the light look until you choose otherwise, even if your computer itself is set to dark.</li>
                    <li>Printed pages always use the light look, to save ink.</li>
                </ul>
            </section>

            {{-- INSTALL THE APP --}}
            <section class="help-section" id="install-the-app" aria-labelledby="install-the-app-title">
                <h2 id="install-the-app-title">Install the app</h2>
                <p>You can add BROMS to your computer or phone like an app: it gets its own icon and opens in its own window, without the browser's address bar. It is the same BROMS, so nothing else changes.</p>

                <div class="help-callout">
                    <x-icon concept="info" />
                    <p data-pwa-status>Installing works in Chrome, Edge and Safari when BROMS is opened from a secure address (starting with https://).</p>
                </div>

                <p data-pwa-install hidden>
                    <a href="#install-desktop" class="btn btn--primary" data-pwa-install-button>
                        <x-icon name="mobile-screen-button" />
                        <span data-pwa-install-label
                              data-pwa-label-insecure="Why can&#039;t I install?"
                              data-pwa-label-ios="Show the iPhone and iPad steps">Install BROMS now</span>
                    </a>
                </p>

                <h3 id="install-desktop">On a computer (Chrome or Microsoft Edge)</h3>
                <ol>
                    <li>Open BROMS in Chrome or Edge and sign in.</li>
                    <li>Choose <strong>Install BROMS app</strong> in your account menu (top right). Or click the install icon <x-icon name="download" /> at the right end of the address bar.</li>
                    <li>Click <strong>Install</strong>.</li>
                    <li>BROMS opens in its own window. Next time, open it from the Start menu, the desktop or the taskbar.</li>
                </ol>

                <h3 id="install-android">On an Android phone or tablet (Chrome)</h3>
                <ol>
                    <li>Open BROMS in Chrome and sign in.</li>
                    <li>Tap <strong>Install BROMS app</strong> in your account menu, or tap the <strong>&#8942;</strong> menu (top right of Chrome) and choose <strong>Install app</strong> or <strong>Add to Home screen</strong>.</li>
                    <li>Tap <strong>Install</strong>. The BROMS icon appears on your home screen.</li>
                </ol>

                <h3 id="install-ios">On an iPhone or iPad (Safari)</h3>
                <ol>
                    <li>Open BROMS in <strong>Safari</strong> (other browsers on iPhone cannot install apps).</li>
                    <li>Tap the <strong>Share</strong> button (a square with an arrow pointing up).</li>
                    <li>Scroll down and tap <strong>Add to Home Screen</strong>, then tap <strong>Add</strong>.</li>
                    <li>Open BROMS from the new icon on your home screen.</li>
                </ol>

                <h3 id="install-trouble">If it does not work</h3>
                <ul>
                    <li><strong>No install button or menu item?</strong> The address must be secure: it must start with <strong>https://</strong>. If your address starts with <strong>http://</strong> followed by numbers (for example http://192.168.1.10), the browser will not install BROMS. BROMS still works in the browser; ask IT for the secure address.</li>
                    <li><strong>"Not secure" warning or certificate error?</strong> Your device does not trust the office's security certificate yet. Ask IT to install it on your device. Do not click past the warning on a computer you do not trust.</li>
                    <li><strong>Already installed?</strong> The install option disappears once BROMS is installed. Look for BROMS in your Start menu or on your home screen.</li>
                    <li><strong>"You are offline" page?</strong> Your device cannot reach the office server. Check your Wi-Fi or network cable, then choose <em>Try again</em>.</li>
                    <li><strong>To remove the app:</strong> on a computer, open BROMS, click the <strong>&#8943;</strong> menu at the top of its window and choose <em>Uninstall</em>. On a phone, press and hold the icon and choose <em>Remove</em> or <em>Uninstall</em>.</li>
                </ul>
                <p class="help-note">For IT: installing as an app needs BROMS served over HTTPS (or opened as localhost). The setup is described in <code>docs/DOCKER.md</code>, section "Install as an app &amp; HTTPS".</p>
            </section>

            {{-- ADMIN --}}
            @if($show['admin'])
            <section class="help-section" id="admin" aria-labelledby="admin-title">
                <h2 id="admin-title">For administrators</h2>
                <p>The <strong>Settings</strong> part of the menu holds the lists everything else depends on, and who can use BROMS. You can open:</p>
                <ul class="help-links">
                    @foreach($settingsItems as $settingsItem)
                    <li><a href="{{ $settingsItem['url'] }}">{{ $settingsItem['label'] }}</a></li>
                    @endforeach
                </ul>
                <ul>
                    <li>Set up <strong>fiscal years</strong> and <strong>offices &amp; divisions</strong> first: PAPs, tasks and reports use them.</li>
                    <li><strong>Review workflows</strong> decide who checks each kind of task, and in what order. Link a workflow to a <strong>task type</strong> so new tasks of that type use it.</li>
                    <li>Give each person only the <strong>role</strong> they need. Deactivate accounts of people who leave instead of sharing them.</li>
                </ul>

                @can('system.manage')
                <h3 id="admin-system-mode">System mode: Demo or Production</h3>
                <ul>
                    <li><strong>Demo mode</strong> fills BROMS with sample sectors, people, PAPs, tasks and documents for training. An orange <strong>DEMO MODE</strong> strip shows at the top of every page, and the sign-in page lists the demo accounts.</li>
                    <li><strong>Production</strong> is for real work. <strong>Switch to Production</strong> deletes all records and every account except yours, so make a backup first. You must type <strong>RESET</strong> and your password to confirm. Google Drive folders are not touched.</li>
                    <li>Demo data cannot be loaded once real work is stored, so the two never mix.</li>
                </ul>

                <h3 id="admin-setup">The setup wizard</h3>
                <p>After switching to Production, BROMS opens a short setup wizard for people who manage the system. Everyone else sees a &ldquo;being set up&rdquo; page until it is finished. The steps are:</p>
                <ol>
                    <li><strong>Sectors</strong>: the offices of the organisation.</li>
                    <li><strong>Divisions</strong> under each sector (and sections, if you use them).</li>
                    <li><strong>Fiscal year</strong>: add the current year and make it active. Making a year active closes the year that was active before, and a closed year cannot be opened again.</li>
                    <li><strong>Numbering</strong> (optional): how control numbers look.</li>
                    <li><strong>Optional extras</strong>: positions, fund sources and programs. You can add these later in Settings.</li>
                </ol>

                <h3 id="admin-numbering">Numbering</h3>
                <p>In <strong>Settings &rsaquo; System mode</strong>, the <strong>Numbering</strong> tab sets how control numbers look for incoming, outgoing and digital documents, tasks and PAPs. Build each format from parts such as the year, the month and a counter; the screen shows the next number before you save. Changes apply to <strong>new records only</strong>: numbers already given stay the same, and search still finds them.</p>
                @endcan

                @if($show['actAs'])
                <p>To see BROMS exactly as another person does, see <a href="#act-as">Act as another user</a>.</p>
                @endif
            </section>
            @endif

            {{-- ACT AS ANOTHER USER (App\Services\Impersonation, users.impersonate) --}}
            @if($show['actAs'])
            <section class="help-section" id="act-as" aria-labelledby="act-as-title">
                <h2 id="act-as-title">Act as another user</h2>
                <p><strong>Act as</strong> lets you use BROMS as another person, to see exactly what they see. Use it to help someone who is stuck, to check that a role has the right access, or to finish an urgent step for someone who is away. Only Super and System Administrators with the <em>users.impersonate</em> permission can do this.</p>

                <h3 id="act-as-start">Start acting as someone</h3>
                <ol>
                    <li>Open your name (top right) and choose <strong>Act as…</strong>. Or open <strong>Settings &rsaquo; Access &rsaquo; Users</strong> and press <strong>Act as</strong> on the person&rsquo;s row.</li>
                    <li>Choose a <strong>Role</strong> to narrow the list, then type the person&rsquo;s name under <strong>Person</strong> and pick them.</li>
                    <li>Type a <strong>Reason</strong> (optional, but it helps later), for example &ldquo;Helping with a returned task&rdquo;.</li>
                    <li>Confirm. BROMS then shows their menu, their home page and their work.</li>
                </ol>

                <h3 id="act-as-rules">Rules</h3>
                <ul>
                    <li>You cannot act as an administrator, as an account that is turned off (inactive), or as yourself.</li>
                    <li>Whatever you do while acting is done <strong>as that person</strong>. For example, a review you approve counts as their approval, so the workflow moves on exactly as if they had done it. Act with care, and only when there is a good reason.</li>
                    <li>While you act, some things stay off: their profile and password, the tour, marking their notifications as read, notifications on their devices, users, roles and permissions, System mode and settings, the Google connection, and starting another act-as.</li>
                    <li><strong>Dark mode</strong> then changes only your own screen, not the person&rsquo;s saved choice.</li>
                </ul>

                <h3 id="act-as-banner">The strip at the top, and how to return</h3>
                <ul>
                    <li>While you act, a blue strip at the top of every page says <strong>You are acting as</strong> the person, with their role and office. The browser tab title starts with &ldquo;[Acting as]&rdquo;. The strip is not printed.</li>
                    <li>To come back, press <strong>Return to my account</strong> in that strip, or choose it in your account menu. <strong>Sign out</strong> also takes you back to your own account instead of signing you out.</li>
                    <li>Acting stops by itself after {{ \App\Services\Impersonation::IDLE_MINUTES }} minutes without activity, or straight away if your own account loses this permission or is turned off.</li>
                </ul>

                <h3 id="act-as-log">Everything is recorded</h3>
                <ul>
                    <li>Each change you make while acting is recorded with your name too, for example &ldquo;Aida Admin (acting as Jamal Usman)&rdquo; in a task&rsquo;s history, a document&rsquo;s routing and a PAP&rsquo;s budget changes. Notifications sent while acting say so as well.</li>
                    <li><strong>Settings &rsaquo; Access &rsaquo; Act-as history</strong> lists every visit: who acted as whom, when, for how long, the reason and how it ended.</li>
                </ul>
            </section>
            @endif

            {{-- FAQ --}}
            <section class="help-section" id="faq" aria-labelledby="faq-title">
                <h2 id="faq-title">Questions and answers</h2>

                <details class="help-faq">
                    <summary>I cannot see a page my colleague can see.</summary>
                    <p>BROMS shows each person only what their role allows. Ask your System Administrator if you need access.</p>
                </details>

                <details class="help-faq">
                    <summary>I forgot my password.</summary>
                    <p>Ask your System Administrator to reset it. If you can still sign in, change it on your profile page.</p>
                </details>

                <details class="help-faq">
                    <summary>I pressed a button by mistake.</summary>
                    <p>BROMS asks you to confirm before it deletes, sends or approves anything. If something was already done, contact your supervisor or the System Administrator.</p>
                </details>

                <details class="help-faq" id="faq-acting-as">
                    <summary>A history entry says an administrator was &ldquo;acting as&rdquo; me.</summary>
                    <p>A System Administrator used BROMS as you, usually to help with a problem or to finish an urgent step. It is recorded so everyone can see who really did it. If you did not expect it, ask your System Administrator; every visit is listed with its reason.</p>
                </details>

                <details class="help-faq">
                    <summary>Does BROMS work without the network?</summary>
                    <p>No. BROMS needs the office network. When the network is down you will see a "You are offline" page; try again once it is back.</p>
                </details>
            </section>

        </div>
    </div>
</div>
@endsection
