<?php

namespace App\Notifications;

use Illuminate\Notifications\DatabaseNotification;

/**
 * How a stored (database) notification is shown and where it leads.
 *
 * Notifications store record ids (task_id, document_id) and a type, never
 * an absolute URL: the URL is built here, at render time, from the
 * current request's host, so links work on the office LAN as well as on
 * localhost. Rows written before this change carry an absolute "url";
 * only its path, query and fragment are kept (the scheme and host are
 * dropped), so an old localhost:8000 link still opens on the LAN.
 * Notifications about something other than a task or document (activity
 * and to-do reminders, the push test) store a same-site relative "url",
 * which goes through the same path-only handling.
 *
 * Used by notifications/index, the topbar dropdown (layouts/app) and
 * NotificationController@open.
 */
final class NotificationPresenter
{
    /** Title per notification type (sentence case). */
    public const TITLES = [
        'task_assigned' => 'Task assigned to you',
        'task_reassigned' => 'Task reassigned to you',
        'task_returned' => 'Task returned for revision',
        'task_submitted_for_review' => 'Task waiting on your review',
        'task_overdue' => 'Your task is overdue',
        'task_overdue_supervisor' => 'Staff task overdue',
        'document_routed' => 'Document routed',
        'document_returned' => 'Document returned',
        'task_due_today' => 'Task due today',
        'task_due_tomorrow' => 'Task due tomorrow',
        'activity_starts_today' => 'Activity starts today',
        'activity_starts_tomorrow' => 'Activity starts tomorrow',
        'todo_due_today' => 'To-do due today',
        'push_test' => 'BROMS notifications are on',
    ];

    /** What the record is, for the "Task: …" / "Document: …" line. */
    public const RECORD_LABELS = [
        'task' => 'Task',
        'document' => 'Document',
    ];

    /**
     * The stored payload of a notification row, or the payload itself when
     * an array is passed (SendsWebPush passes toDatabase() output). Always
     * an array, even for a malformed row.
     */
    public static function data(DatabaseNotification|array $notification): array
    {
        $data = $notification instanceof DatabaseNotification ? $notification->data : $notification;

        return is_array($data) ? $data : [];
    }

    /** The payload's "type" key (e.g. task_assigned), or '' when missing. */
    public static function type(DatabaseNotification|array $notification): string
    {
        return (string) (self::data($notification)['type'] ?? '');
    }

    /**
     * Human-readable title, e.g. "Task returned for revision". Unknown types
     * fall back to a stored "title", then "Notification".
     */
    public static function title(DatabaseNotification|array $notification): string
    {
        $data = self::data($notification);
        $type = self::type($data);

        // Document titles name the receiving unit, which TITLES cannot.
        if (in_array($type, ['document_routed', 'document_returned'], true)) {
            $verb = $type === 'document_routed' ? 'routed' : 'returned';
            $toType = $data['to_type'] ?? null;
            $toLabel = trim((string) ($data['to_label'] ?? ''));

            if ($toType === 'user' || $toLabel === '') {
                return 'Document '.$verb.' to you';
            }

            return 'Document '.$verb.' to '.$toLabel;
        }

        return self::TITLES[$type] ?? (filled($data['title'] ?? null) ? (string) $data['title'] : 'Notification');
    }

    /**
     * Body text: the stored message (or a generic line when empty), with an
     * "acting as" note appended when an administrator sent it while acting
     * as someone else (RecordsActingAdmin).
     */
    public static function message(DatabaseNotification|array $notification): string
    {
        $data = self::data($notification);
        $message = trim((string) ($data['message'] ?? ''));
        $message = $message !== '' ? $message : 'You have a new notification.';

        // Sent while an administrator was acting as the sender ("Act as").
        $admin = trim((string) ($data['acting_by_name'] ?? ''));

        if (! empty($data['acting_by']) && $admin !== '') {
            $message .= ' Done by '.$admin.' while acting as this person.';
        }

        return $message;
    }

    /**
     * The record the notification is about, e.g.
     * ['kind' => 'Document', 'code' => 'I-2026-11-0003', 'title' => 'Request for …'].
     * Null for notifications not about a task or document (reminders for
     * activities and to-dos, the push test).
     *
     * @return array{kind: string, code: ?string, title: ?string}|null
     */
    public static function record(DatabaseNotification|array $notification): ?array
    {
        $data = self::data($notification);

        if (! empty($data['document_id'])) {
            return [
                'kind' => self::RECORD_LABELS['document'],
                'code' => $data['control_no'] ?? null,
                'title' => $data['subject'] ?? null,
            ];
        }

        if (! empty($data['task_id'])) {
            return [
                'kind' => self::RECORD_LABELS['task'],
                'code' => $data['control_no'] ?? null,
                'title' => $data['task_title'] ?? null,
            ];
        }

        return null;
    }

    /**
     * The record the notification points at, as [kind, id] with kind
     * 'document' or 'task' (a document wins when both are stored, the same
     * order url() uses), or null for legacy rows with only a stored URL.
     *
     * @return array{0: 'document'|'task', 1: int}|null
     */
    public static function target(DatabaseNotification|array $notification): ?array
    {
        $data = self::data($notification);

        if (self::validId($data['document_id'] ?? null)) {
            return ['document', (int) $data['document_id']];
        }

        if (self::validId($data['task_id'] ?? null)) {
            return ['task', (int) $data['task_id']];
        }

        return null;
    }

    /**
     * Where the notification leads, built now from the stored ids:
     * documents.show, tasks.show, the path of a legacy "url", or the
     * notifications list.
     */
    public static function url(DatabaseNotification|array $notification): string
    {
        $data = self::data($notification);

        if (self::validId($data['document_id'] ?? null)) {
            return route('documents.show', (int) $data['document_id']);
        }

        if (self::validId($data['task_id'] ?? null)) {
            return route('tasks.show', (int) $data['task_id']);
        }

        $path = self::legacyPath($data['url'] ?? null);

        return $path !== null ? url($path) : route('notifications.index');
    }

    /**
     * Path, query and fragment of a stored absolute URL ("http://localhost:8000/tasks/4?x=1#c"
     * -> "/tasks/4?x=1#c"). Null for anything that is not a same-site path,
     * so a stored URL can never send the user to another host.
     */
    public static function legacyPath(mixed $url): ?string
    {
        if (! is_string($url) || trim($url) === '' || str_contains($url, '\\')) {
            return null;
        }

        $parts = parse_url(trim($url));

        if ($parts === false) {
            return null;
        }

        $path = $parts['path'] ?? '';

        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
            return null;
        }

        return $path
            .(isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '')
            .(isset($parts['fragment']) && $parts['fragment'] !== '' ? '#'.$parts['fragment'] : '');
    }

    /** A positive integer id, stored as int or digit-only string. */
    private static function validId(mixed $id): bool
    {
        return (is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0;
    }
}
