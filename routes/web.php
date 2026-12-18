<?php

/*
 * Web routes: every page, form post and small JSON endpoint of BROMS.
 * Loaded by bootstrap/app.php under the "web" middleware group (session,
 * CSRF, plus HandleImpersonation and EnsureSystemReady).
 *
 * Order: public entry points, guest-only sign-in, then one "auth" group for
 * everything that needs a signed-in user. The module files documents.php,
 * monitoring.php and system.php are required at the end of that group.
 *
 * Middleware used here:
 *   can:<permission>   role permission check (administrators pass every
 *                      gate through Gate::before, except users.impersonate)
 *   not-impersonating  turned off while acting as another user
 *   throttle:N,M       at most N requests per M minutes
 * A route without can: checks access in its controller or policy.
 */

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CalendarEventController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FiscalYearManagementController;
use App\Http\Controllers\FundSourceManagementController;
use App\Http\Controllers\GoogleDriveController;
use App\Http\Controllers\GoogleDriveFolderController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\LookupController;
use App\Http\Controllers\MyWorkController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationalManagementController;
use App\Http\Controllers\OutputManagementController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProgramManagementController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\RoleManagementController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskTypeController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\WorkflowTemplateController;
use Illuminate\Http\Request;
use App\Services\HolidayService;
use Illuminate\Support\Facades\Route;

// Root URL: redirect to /login (signed-in users are then sent on to the
// dashboard by the guest middleware).
Route::get('/', function () {
    return redirect()->route('login');
});

// LIAISON PAGE opened from the task's printed QR code: the task is found
// by its qr_review_token, and a receiving office records the routing.
// Still inside the auth group, so the visitor must be signed in.
Route::get('/liaison/task/{token}', [TaskController::class, 'liaisonView'])
    ->name('liaison.task.show');

Route::post(
    '/liaison/task/{token}/routing/{routing}/update',
    [TaskController::class, 'liaisonUpdateRouting']
)->name('liaison.routing.update');

// GOOGLE SIGN-IN (Socialite). Only existing, active BROMS accounts get in
// (GoogleAuthController::callback). Turned off while acting as someone else.
Route::get('/auth/google', [GoogleAuthController::class, 'redirect'])
    ->middleware('not-impersonating')
    ->name('auth.google');

Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])
    ->middleware('not-impersonating')
    ->name('auth.google.callback');

// EMAIL AND PASSWORD SIGN-IN (guests only).
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->name('login.store');
});

Route::get('/test-holidays', function (HolidayService $holidayService) {
    return response()->json(
        $holidayService->getPhilippineHolidays(2026)
    );
});

// Everything below needs a signed-in user.
Route::middleware('auth')->group(function () {

    // DASHBOARD (home page after sign-in) and sign-out.
    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->name('dashboard');

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    // GLOBAL SEARCH (topbar). Results are scoped per module in the controller.
    Route::get('/search', [SearchController::class, 'index'])
        ->name('search.index');

    // LIVE SEARCH for searchable dropdowns (public/js/select.js, data-remote).
    // JSON, at most 20 rows, each list scoped and permission-checked in
    // LookupController.
    Route::prefix('lookup')->name('lookup.')->middleware('throttle:60,1')->group(function () {
        Route::get('/users', [LookupController::class, 'users'])->name('users');
        Route::get('/paps', [LookupController::class, 'paps'])->name('paps');
        Route::get('/tasks', [LookupController::class, 'tasks'])->name('tasks');
        Route::get('/documents', [LookupController::class, 'documents'])->name('documents');
        Route::get('/offices', [LookupController::class, 'offices'])->name('offices');
    });

    // MY PROFILE (own account only; never while acting as someone else)
    Route::get('/profile', [ProfileController::class, 'show'])
        ->middleware('not-impersonating')
        ->name('profile.show');

    Route::patch('/profile', [ProfileController::class, 'update'])
        ->middleware('not-impersonating')
        ->name('profile.update');

    Route::put('/profile/password', [ProfileController::class, 'password'])
        ->middleware(['not-impersonating', 'throttle:6,1'])
        ->name('profile.password');

    // Light / dark theme for the signed-in account (public/js/theme.js,
    // My profile > Appearance). Not while acting as someone else: the
    // switch then changes only this browser, never their saved choice.
    Route::patch('/profile/theme', [ProfileController::class, 'theme'])
        ->middleware(['not-impersonating', 'throttle:30,1'])
        ->name('profile.theme');

    // USER'S GUIDE and the quick tour (own account only; public/js/tour.js).
    Route::get('/help', [HelpController::class, 'index'])
        ->name('help.index');

    Route::post('/help/tour/complete', [HelpController::class, 'completeTour'])
        ->middleware(['not-impersonating', 'throttle:30,1'])
        ->name('help.tour.complete');

    Route::post('/help/tour/reset', [HelpController::class, 'resetTour'])
        ->middleware(['not-impersonating', 'throttle:30,1'])
        ->name('help.tour.reset');

    // MY WORK (private to-dos, board and notes; owner-only)
    Route::prefix('my-work')->name('my-work.')->group(function () {
        Route::get('/', [MyWorkController::class, 'index'])->name('index');
        Route::patch('/view', [MyWorkController::class, 'updateView'])->name('view');
        Route::post('/reorder', [MyWorkController::class, 'reorder'])->name('reorder');
        Route::post('/items', [MyWorkController::class, 'store'])->name('items.store');
        Route::patch('/items/{item}', [MyWorkController::class, 'update'])->whereNumber('item')->name('items.update');
        Route::patch('/items/{item}/toggle', [MyWorkController::class, 'toggle'])->whereNumber('item')->name('items.toggle');
        Route::delete('/items/{item}', [MyWorkController::class, 'destroy'])->whereNumber('item')->name('items.destroy');
        Route::post('/items/{item}/restore', [MyWorkController::class, 'restore'])->whereNumber('item')->name('items.restore');
        Route::post('/tasks/{task}/move', [MyWorkController::class, 'moveTask'])->whereNumber('task')->name('tasks.move');

        // My Work tabs: tasks assigned to me (formerly My Tasks) and tasks
        // waiting for my review (formerly the Action Center). Both list only
        // the signed-in user's own work.
        Route::get('/tasks', [TaskController::class, 'myTasks'])->name('tasks');
        Route::get('/reviews', [TaskController::class, 'myReviews'])->name('reviews');
    });

    // USER MANAGEMENT: list, add, edit and activate/deactivate accounts.
    // One user-management.* permission per action; never while acting as
    // another user.
    Route::get('/user-management', [UserManagementController::class, 'index'])
        ->middleware(['can:user-management.view', 'not-impersonating'])
        ->name('users.index');

    Route::post('/user-management', [UserManagementController::class, 'store'])
        ->middleware(['can:user-management.create', 'not-impersonating'])
        ->name('users.store');

    Route::put('/user-management/{user}', [UserManagementController::class, 'update'])
        ->middleware(['can:user-management.update', 'not-impersonating'])
        ->name('users.update');

    Route::patch('/user-management/{user}/status', [UserManagementController::class, 'toggleStatus'])
        ->middleware(['can:user-management.status', 'not-impersonating'])
        ->name('users.toggle-status');

    // ROLE MANAGEMENT: list, add, edit and delete roles and their
    // permissions. One role-management.* permission per action; never while
    // acting as another user.
    Route::get('/role-management', [RoleManagementController::class, 'index'])
        ->middleware(['can:role-management.view', 'not-impersonating'])
        ->name('roles.index');

    Route::post('/role-management', [RoleManagementController::class, 'store'])
        ->middleware(['can:role-management.create', 'not-impersonating'])
        ->name('roles.store');

    Route::put('/role-management/{role}', [RoleManagementController::class, 'update'])
        ->middleware(['can:role-management.update', 'not-impersonating'])
        ->name('roles.update');

    Route::delete('/role-management/{role}', [RoleManagementController::class, 'destroy'])
        ->middleware(['can:role-management.delete', 'not-impersonating'])
        ->name('roles.destroy');

    // ORGANIZATIONAL STRUCTURE (offices, divisions, units, positions).
    // List page: organization-management.view.
    Route::middleware('can:organization-management.view')->group(function () {
        Route::get('/organizational-management', [
            OrganizationalManagementController::class,
            'index',
        ])->name('organization.index');
    });

    // Add offices, divisions, units and positions
    // (organization-management.create). Edits are further down.
    Route::middleware('can:organization-management.create')->group(function () {

        Route::post('/organizational-management/offices', [
            OrganizationalManagementController::class,
            'storeOffice',
        ])->name('organization.offices.store');

        Route::post('/organizational-management/divisions', [
            OrganizationalManagementController::class,
            'storeDivision',
        ])->name('organization.divisions.store');

        Route::post('/organizational-management/units', [
            OrganizationalManagementController::class,
            'storeUnit',
        ])->name('organization.units.store');

        Route::post('/organizational-management/positions', [
            OrganizationalManagementController::class,
            'storePosition',
        ])->name('organization.positions.store');
    });

    // TASK TYPES (Settings > Task types): own permissions since Step 13
    // (docs/PERMISSIONS.md). Deactivating (destroy) is an update.
    Route::get('/task-types', [TaskTypeController::class, 'index'])
        ->middleware('can:task-types.view')
        ->name('task-types.index');

    Route::post('/task-types', [TaskTypeController::class, 'store'])
        ->middleware('can:task-types.create')
        ->name('task-types.store');

    Route::match(['put', 'patch'], '/task-types/{task_type}', [TaskTypeController::class, 'update'])
        ->middleware('can:task-types.update')
        ->name('task-types.update');

    Route::delete('/task-types/{task_type}', [TaskTypeController::class, 'destroy'])
        ->middleware('can:task-types.update')
        ->name('task-types.destroy');

    // REFERENCE DATA (read-only pages). Each list page uses its own view
    // permission; create/update actions stay behind organization-management.*
    // and every action button in these views is wrapped in @can.
    Route::get('/fiscal-years', [FiscalYearManagementController::class, 'index'])
        ->middleware('can:fiscal-year-management.view')
        ->name('fiscal-years.index');

    Route::patch(
        '/fiscal-years/{fiscalYear}/deactivate',
        [FiscalYearManagementController::class, 'deactivate']
    )->name('fiscal-years.deactivate');

    Route::get('/workflow-templates', [WorkflowTemplateController::class, 'index'])
        ->middleware('can:workflow-templates.view')
        ->name('workflow-templates.index');

    Route::get('/fund-sources', [FundSourceManagementController::class, 'index'])
        ->middleware('can:fund-sources.view')
        ->name('fund-sources.index');

    Route::get('/programs', [ProgramManagementController::class, 'index'])
        ->middleware('can:programs.view')
        ->name('programs.index');

    Route::get('/programs/{program}/outputs', [OutputManagementController::class, 'index'])
        ->middleware(['can:programs.view', 'can:outputs.view'])
        ->name('programs.outputs.index');

    // EDIT ACTIONS for the organizational structure and for the reference
    // data above. Every route here needs organization-management.update (the
    // fiscal-year, fund-source, program and workflow-template .create /
    // .update permissions are not checked by these routes); the output
    // routes also need outputs.create / outputs.update.
    Route::middleware('can:organization-management.update')->group(function () {

        // Offices, divisions, units, positions: edit and activate/deactivate.
        Route::put('/organizational-management/offices/{office}', [
            OrganizationalManagementController::class,
            'updateOffice',
        ])->name('organization.offices.update');

        Route::put('/organizational-management/divisions/{division}', [
            OrganizationalManagementController::class,
            'updateDivision',
        ])->name('organization.divisions.update');

        Route::put('/organizational-management/units/{unit}', [
            OrganizationalManagementController::class,
            'updateUnit',
        ])->name('organization.units.update');

        Route::put('/organizational-management/positions/{position}', [
            OrganizationalManagementController::class,
            'updatePosition',
        ])->name('organization.positions.update');

        Route::patch('/organizational-management/{type}/{id}/status', [
            OrganizationalManagementController::class,
            'toggleStatus',
        ])->name('organization.status');

        // Fiscal years: add, edit, make active, close.
        Route::post('/fiscal-years', [FiscalYearManagementController::class, 'store'])
            ->name('fiscal-years.store');

        Route::put('/fiscal-years/{fiscalYear}', [FiscalYearManagementController::class, 'update'])
            ->name('fiscal-years.update');

        Route::patch('/fiscal-years/{fiscalYear}/activate', [FiscalYearManagementController::class, 'activate'])
            ->name('fiscal-years.activate');

        Route::patch('/fiscal-years/{fiscalYear}/close', [FiscalYearManagementController::class, 'close'])
            ->name('fiscal-years.close');

        // Workflow templates, their steps (stages) and step assignees.
        Route::post('/workflow-templates', [
            WorkflowTemplateController::class,
            'store',
        ])->name('workflow-templates.store');

        Route::post('/workflow-templates/{workflowTemplate}/steps', [
            WorkflowTemplateController::class,
            'storeStep',
        ])->name('workflow-templates.steps.store');

        Route::put('/workflow-templates/{workflowTemplate}', [
            WorkflowTemplateController::class,
            'update',
        ])->name('workflow-templates.update');

        Route::post('/workflow-templates/{workflowTemplate}/toggle-status', [
            WorkflowTemplateController::class,
            'toggleStatus',
        ])->name('workflow-templates.toggle-status');

        Route::put('/workflow-templates/{workflowTemplate}/steps/{workflowStep}', [
            WorkflowTemplateController::class,
            'updateStep',
        ])->name('workflow-templates.steps.update');

        Route::delete('/workflow-templates/{workflowTemplate}/steps/{workflowStep}', [
            WorkflowTemplateController::class,
            'destroyStep',
        ])->name('workflow-templates.steps.destroy');

        Route::put('/workflow-templates/{workflowTemplate}/reorder-steps', [
            WorkflowTemplateController::class,
            'reorderSteps',
        ])->name('workflow-templates.steps.reorder');

        Route::post('/workflow-templates/{workflowTemplate}/steps/{workflowStep}/assignees', [
            WorkflowTemplateController::class,
            'storeAssignee',
        ])->name('workflow-templates.assignees.store');

        Route::delete('/workflow-templates/{workflowTemplate}/steps/{workflowStep}/assignees/{assignee}', [
            WorkflowTemplateController::class,
            'destroyAssignee',
        ])->name('workflow-templates.assignees.destroy');

        Route::delete('/workflow-templates/{workflowTemplate}', [
            WorkflowTemplateController::class,
            'destroy',
        ])->name('workflow-templates.destroy');

        // Fund sources.
        Route::post('/fund-sources', [FundSourceManagementController::class, 'store'])
            ->name('fund-sources.store');

        Route::put('/fund-sources/{fundSource}', [FundSourceManagementController::class, 'update'])
            ->name('fund-sources.update');

        Route::post('/fund-sources/{fundSource}/toggle-status', [FundSourceManagementController::class, 'toggleStatus'])
            ->name('fund-sources.toggle-status');

        // Programs.
        Route::post('/programs', [ProgramManagementController::class, 'store'])
            ->name('programs.store');

        Route::put('/programs/{program}', [ProgramManagementController::class, 'update'])
            ->name('programs.update');

        Route::post('/programs/{program}/toggle-status', [
            ProgramManagementController::class,
            'toggleStatus',
        ])->name('programs.toggle-status');

        // Outputs under a program (each also needs its outputs.* permission).
        Route::prefix('programs/{program}/outputs')
            ->name('programs.outputs.')
            ->group(function () {

                Route::post('/', [OutputManagementController::class, 'store'])
                    ->middleware('can:outputs.create')
                    ->name('store');

                Route::put('/{output}', [OutputManagementController::class, 'update'])
                    ->middleware('can:outputs.update')
                    ->name('update');

                Route::post('/{output}/toggle-status', [
                    OutputManagementController::class,
                    'toggleStatus',
                ])
                    ->middleware('can:outputs.update')
                    ->name('toggle-status');
            });
    });

    // GOOGLE DRIVE: connect the Drive account (OAuth connect / callback),
    // list folders and create the root folder. google-drive.manage; never
    // while acting as another user.
    Route::middleware(['can:google-drive.manage', 'not-impersonating'])
        ->prefix('google/drive')
        ->name('google.drive.')
        ->group(function () {

            Route::get('/connect', [GoogleDriveController::class, 'connect'])
                ->name('connect');

            Route::get('/callback', [GoogleDriveController::class, 'callback'])
                ->name('callback');

            Route::get('/folders', [GoogleDriveFolderController::class, 'index'])
                ->name('folders.index');

            Route::post('/folders/root', [GoogleDriveFolderController::class, 'createRootFolder'])
                ->name('folders.root.create');
        });

    // TASKS. No route-level permission: TaskController checks access in each
    // action (for example tasks.create on store, assigned personnel on
    // start / submit, the reviewer on review actions).
    Route::get('/tasks', [TaskController::class, 'index'])
        ->name('tasks.index');

    Route::get('/tasks/create', [TaskController::class, 'create'])
        ->name('tasks.create');

    // Task form: review workflow previews (JSON, permission-checked in the
    // controller; the form also embeds them, these refresh them).
    Route::get('/tasks/workflow-options', [TaskController::class, 'workflowOptions'])
        ->middleware('throttle:60,1')
        ->name('tasks.workflow-options');

    Route::get('/task-types/{taskType}/workflow-preview', [TaskController::class, 'taskTypeWorkflowPreview'])
        ->whereNumber('taskType')
        ->middleware('throttle:60,1')
        ->name('task-types.workflow-preview');

    // Save a new task; open one task's page.
    Route::post('/tasks', [TaskController::class, 'store'])
        ->name('tasks.store');

    Route::get('/tasks/{task}', [TaskController::class, 'show'])
        ->name('tasks.show');

    // PAP Activity Management (each action behind its own permission;
    // PapActivityPolicy adds the PAP scope inside the controller).
    Route::get('/activities', [ActivityController::class, 'index'])->middleware('can:activities.view')->name('activities.index');
    Route::get('/activities/create', [ActivityController::class, 'create'])->middleware('can:activities.create')->name('activities.create');
    Route::post('/activities', [ActivityController::class, 'store'])->middleware('can:activities.create')->name('activities.store');
    Route::get('/activities/{activity}', [ActivityController::class, 'show'])->middleware('can:activities.view')->name('activities.show');
    Route::get('/activities/{activity}/edit', [ActivityController::class, 'edit'])->middleware('can:activities.update')->name('activities.edit');
    Route::put('/activities/{activity}', [ActivityController::class, 'update'])->middleware('can:activities.update')->name('activities.update');
    Route::delete('/activities/{activity}', [ActivityController::class, 'destroy'])->middleware('can:activities.delete')->name('activities.destroy');

    // Assigned personnel forward the task to its next review group (the
    // first call submits it for review).
    Route::post('/tasks/{task}/submit-for-review', [
        TaskController::class,
        'submitForReview',
    ])->name('tasks.submit-for-review');

    // Old addresses (bookmarks, stored notifications): permanent redirect to
    // the My Work tabs, keeping the query string (?view=, ?status=, ?page=).
    Route::get('/my-tasks', fn(Request $request) => redirect()->to(
        route('my-work.tasks') . (($query = $request->getQueryString()) ? '?' . $query : ''),
        301
    ))->name('tasks.my');

    // Task attachments: upload and download (inline preview is further down).
    Route::post('/tasks/{task}/attachments', [TaskController::class, 'uploadAttachment'])
        ->name('tasks.attachments.upload');

    Route::get('/task-attachments/{attachment}/download', [TaskController::class, 'downloadAttachment'])
        ->name('tasks.attachments.download');

    // Administrator override of one internal reviewer's status (reviewers use
    // reviewer-action below), and an assignee's update of one external
    // routing. TaskController checks the row belongs to {task}.
    Route::put('/tasks/{task}/reviews/{review}/status', [TaskController::class, 'updateReviewerStatus'])
        ->name('tasks.reviews.update-status');

    Route::put('/tasks/{task}/routings/{routing}/status', [TaskController::class, 'updateRoutingStatus'])
        ->name('tasks.routings.update-status');

    // Old address of My Work > reviews (same redirect rule as /my-tasks).
    Route::get('/my-reviews', fn(Request $request) => redirect()->to(
        route('my-work.reviews') . (($query = $request->getQueryString()) ? '?' . $query : ''),
        301
    ))->name('tasks.my-reviews');

    // A reviewer's decision on their own review step.
    Route::put(
        '/tasks/{task}/reviews/{review}/reviewer-action',
        [TaskController::class, 'reviewerAction']
    )->name('tasks.reviews.reviewer-action');

    // Send a returned task back to the review group that returned it.
    Route::post(
        '/tasks/{task}/resubmit-for-review',
        [TaskController::class, 'resubmitForReview']
    )->name('tasks.resubmit-for-review');



    // PNG QR code that links to the liaison page (anyone who may open the task).
    Route::get(
        '/tasks/{task}/qr-code',
        [TaskController::class, 'qrCode']
    )->name('tasks.qr-code');

    // Assigned personnel start a Pending task (moves it to In Progress).
    Route::post('/tasks/{task}/start', [TaskController::class, 'startTask'])
        ->name('tasks.start');

    // Task page Comments tab (anyone who may open the task; checked in the controller).
    Route::post('/tasks/{task}/comments', [TaskController::class, 'storeComment'])
        ->middleware('throttle:30,1')
        ->name('tasks.comments.store');

    // NOTIFICATION CENTER (own notifications only).
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');

    // Acting as someone (App\Services\Impersonation) leaves their read state alone.
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])
        ->middleware('not-impersonating')
        ->name('notifications.read');

    Route::patch('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead'])
        ->middleware('not-impersonating')
        ->name('notifications.markAllAsRead');

    // Hand the task to another assignee (checked in TaskController).
    Route::patch('/tasks/{task}/reassign', [TaskController::class, 'reassign'])
        ->name('tasks.reassign');

    // Open a notification: marks it read (not while acting as someone) and
    // redirects to its task or document, or back to the list if that is
    // no longer visible.
    Route::get('/notifications/{notification}/open', [NotificationController::class, 'open'])
        ->name('notifications.open');

    // DEVICE PUSH NOTIFICATIONS (public/js/push.js, public/sw.js)
    Route::post('/push/subscribe', [PushSubscriptionController::class, 'store'])
        ->middleware(['not-impersonating', 'throttle:20,1'])
        ->name('push.subscribe');

    Route::post('/push/unsubscribe', [PushSubscriptionController::class, 'destroy'])
        ->middleware(['not-impersonating', 'throttle:20,1'])
        ->name('push.unsubscribe');

    Route::post('/push/test', [PushSubscriptionController::class, 'test'])
        ->middleware(['not-impersonating', 'throttle:5,1'])
        ->name('push.test');

    // Called by the service worker, which has no CSRF token: exempt in
    // bootstrap/app.php, and only replaces a subscription the user already owns.
    Route::post('/push/resubscribe', [PushSubscriptionController::class, 'resubscribe'])
        ->middleware(['not-impersonating', 'throttle:20,1'])
        ->name('push.resubscribe');

    // Inline preview of a task attachment.
    Route::get(
        '/tasks/attachments/{attachment}/preview',
        [TaskController::class, 'previewAttachment']
    )->name('tasks.attachments.preview');

    // CALENDAR page and its JSON events feed (no route-level permission).
    Route::get('/calendar', [CalendarController::class, 'index'])
        ->name('calendar.index');

    Route::get('/calendar/events', [CalendarController::class, 'events'])
        ->name('calendar.events');

    // Office calendar entries (holidays, meetings…): calendar.manage only,
    // CalendarEventPolicy checked again in the controller.
    Route::middleware('can:calendar.manage')->prefix('calendar/entries')->name('calendar-entries.')->group(function () {
        Route::get('/', [CalendarEventController::class, 'index'])->name('index');
        Route::post('/', [CalendarEventController::class, 'store'])->name('store');
        Route::put('/{calendarEvent}', [CalendarEventController::class, 'update'])->whereNumber('calendarEvent')->name('update');
        Route::patch('/{calendarEvent}/reschedule', [CalendarEventController::class, 'reschedule'])->whereNumber('calendarEvent')->middleware('throttle:60,1')->name('reschedule');
        Route::delete('/{calendarEvent}', [CalendarEventController::class, 'destroy'])->whereNumber('calendarEvent')->name('destroy');
    });

    // Edit and delete a task (delete is a soft delete; checked in
    // TaskController).
    Route::get('/tasks/{task}/edit', [TaskController::class, 'edit'])
        ->name('tasks.edit');

    Route::put('/tasks/{task}', [TaskController::class, 'update'])
        ->name('tasks.update');

    Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])
        ->name('tasks.destroy');

    // Permanent delete (any task, soft-deleted or not, plus its Drive/local
    // files) and restore of a soft-deleted task. Administrators only
    // (checked in the controller). {task} is a raw id so a soft-deleted
    // task still resolves.
    Route::delete('/tasks/{task}/permanent', [TaskController::class, 'forceDestroy'])
        ->whereNumber('task')
        ->name('tasks.force-destroy');

    Route::patch('/tasks/{task}/restore', [TaskController::class, 'restore'])
        ->whereNumber('task')
        ->name('tasks.restore');

    // ACT AS ANOTHER USER (App\Services\Impersonation). Start: administrators
    // with users.impersonate, never while already acting. Stop ("Return to
    // my account"): open to the borrowed account, works only while acting.
    Route::post('/impersonate', [ImpersonationController::class, 'start'])
        ->middleware(['can:users.impersonate', 'not-impersonating', 'throttle:10,1'])
        ->name('impersonate.start');

    Route::post('/impersonate/stop', [ImpersonationController::class, 'stop'])
        ->middleware('throttle:30,1')
        ->name('impersonate.stop');

    // Settings > Access > Act-as history.
    Route::get('/act-as-history', [ImpersonationController::class, 'index'])
        ->middleware(['can:users.impersonate', 'not-impersonating'])
        ->name('impersonate.index');

    // Module route files (one owner each)
    require __DIR__ . '/documents.php';
    require __DIR__ . '/monitoring.php';
    require __DIR__ . '/system.php';
});
