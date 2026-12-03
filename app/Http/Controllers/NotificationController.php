<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Task;
use App\Models\User;
use App\Notifications\NotificationPresenter;
use App\Services\Impersonation;
use App\Services\WorkflowProgressService;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;

/**
 * The signed-in user's notifications: the list (?filter=unread), opening
 * one (marks it read, then goes to its record) and marking read.
 *
 * Links are built at render time by NotificationPresenter from the stored
 * task_id / document_id, so they follow the host the user is on.
 *
 * Every signed-in user may use it; each action only touches the signed-in
 * user's own rows in the notifications table: the list and mark-all go
 * through $user->notifications() / unreadNotifications(), and the actions
 * on one {notification} check authorizeOwner(). While an
 * administrator is acting as someone, read state is left alone: the
 * mark-read routes use the not-impersonating middleware and open() skips
 * markAsRead().
 */
class NotificationController extends Controller
{
    /** Allowed ?filter= values for the list. */
    public const FILTERS = ['all', 'unread'];

    /**
     * Notification center (GET notifications.index): the user's
     * notifications, newest first, all or unread only, with unread and total
     * counts for the filter tabs. Returns the notifications.index view.
     */
    public function index(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        $filter = in_array($request->query('filter'), self::FILTERS, true)
            ? $request->query('filter')
            : 'all';

        $notifications = ($filter === 'unread' ? $user->unreadNotifications() : $user->notifications())
            ->latest()
            ->paginate($this->perPage($request))
            ->withQueryString();

        return view('notifications.index', [
            'notifications' => $notifications,
            'filter' => $filter,
            'unreadCount' => $user->unreadNotifications()->count(),
            // On the "all" tab the paginator total is already the full count.
            'totalCount' => $filter === 'all' ? $notifications->total() : $user->notifications()->count(),
        ]);
    }

    /**
     * Mark one notification read (PATCH notifications.read; owner only, not
     * while acting as someone). Redirects back, or to the list.
     */
    public function markAsRead(DatabaseNotification $notification)
    {
        $this->authorizeOwner($notification);

        $notification->markAsRead();

        return back(fallback: route('notifications.index'))->with('success', 'Notification marked as read.');
    }

    /**
     * Mark every unread notification of the signed-in user read in one
     * update (PATCH notifications.markAllAsRead; not while acting as
     * someone). Redirects back with how many were changed.
     */
    public function markAllAsRead()
    {
        /** @var User $user */
        $user = Auth::user();

        $count = $user->unreadNotifications()->update([
            'read_at' => now(),
        ]);

        return back(fallback: route('notifications.index'))->with(
            'success',
            $count === 1 ? '1 notification marked as read.' : $count.' notifications marked as read.'
        );
    }

    /**
     * Mark read, then go to the record. The URL is rebuilt from the stored
     * ids (older rows: the path of their stored URL), never taken as is.
     *
     * A record that was deleted, or that the user can no longer open (a
     * reassigned task, a document routed out of their Section), sends them
     * back to the list with a message instead of a 404 or 403.
     *
     * GET notifications.open; owner only. Documents are checked with
     * DocumentPolicy::view, tasks with WorkflowProgressService::canOpenTask.
     */
    public function open(DatabaseNotification $notification, WorkflowProgressService $workflow)
    {
        $this->authorizeOwner($notification);

        // An administrator acting as the person leaves it unread for them.
        if (! Impersonation::isActive()) {
            $notification->markAsRead();
        }

        /** @var User $user */
        $user = Auth::user();

        [$kind, $id] = NotificationPresenter::target($notification) ?? [null, null];

        if ($kind === 'document') {
            $document = Document::find($id);

            if (! $document || $user->cannot('view', $document)) {
                return redirect()->route('notifications.index')
                    ->with('error', 'That document was deleted or is no longer shared with you.');
            }
        } elseif ($kind === 'task') {
            // Relations canOpenTask() reads: reviewers, and the PAP's division
            // for the Sector Head check.
            $task = Task::with(['reviews', 'pap.division'])->find($id);

            if (! $task || ! $workflow->canOpenTask($user, $task)) {
                return redirect()->route('notifications.index')
                    ->with('error', 'That task was deleted or is no longer assigned to you.');
            }
        }

        return redirect()->to(NotificationPresenter::url($notification));
    }

    /**
     * 403 unless the notification belongs to the signed-in user. The route
     * binds any notification id, so both the notifiable id and its morph
     * type must match a User.
     */
    private function authorizeOwner(DatabaseNotification $notification): void
    {
        abort_unless(
            (int) $notification->notifiable_id === (int) Auth::id()
            && $notification->notifiable_type === (new User)->getMorphClass(),
            403
        );
    }
}
