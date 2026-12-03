<?php

/*
|--------------------------------------------------------------------------
| Icon concepts
|--------------------------------------------------------------------------
|
| One meaning, one icon. Views ask for a concept (<x-icon concept="edit"/>)
| and get the Font Awesome 6 Free *solid* icon mapped here, so "edit" is a
| pen everywhere and changing an icon is a one-line change. Use
| <x-icon name="..."/> only for a one-off icon that has no concept yet;
| if it repeats, add a concept here.
|
| Values are Font Awesome names without the "fa-" prefix. They must exist
| in public/vendor/fontawesome/css/fontawesome.min.css (checked by
| tests/Feature/DesignComponentsTest.php). Keep docs/DESIGN-SYSTEM.md in
| step with this file.
|
| The groups below only make the file easier to read: <x-icon> merges them
| into one list, so a concept name must be unique across all groups.
|
*/

return [

    // Modules and navigation (sidebar, page headers, search groups).
    'modules' => [
        'dashboard' => 'gauge-high',
        'my-work' => 'briefcase',
        'action-center' => 'list-check',
        'notifications' => 'bell',
        'paps' => 'clipboard-list',
        'activities' => 'bars-progress',
        'tasks' => 'square-check',
        'my-tasks' => 'user-check',
        'my-reviews' => 'clipboard-check',
        'calendar' => 'calendar-days',
        'reports' => 'chart-column',
        'documents' => 'folder-open',
        'incoming' => 'file-import',
        'outgoing' => 'file-export',
        'digital' => 'laptop-file',
        'fiscal-years' => 'calendar',
        'organization' => 'sitemap',
        'sector' => 'building',
        'division' => 'building-user',
        'section' => 'people-group',
        'position' => 'id-badge',
        'users' => 'users',
        'roles' => 'user-shield',
        'workflow-templates' => 'diagram-project',
        'task-types' => 'tags',
        'programs' => 'folder-tree',
        'outputs' => 'bullseye',
        'fund-sources' => 'wallet',
        'budget' => 'peso-sign',
        'google-drive' => 'cloud',
        'audit' => 'clock-rotate-left',
        'search' => 'magnifying-glass',
        'profile' => 'circle-user',
        'settings' => 'gear',
    ],

    // Actions (buttons, row actions, menus).
    'actions' => [
        'add' => 'plus',
        'create' => 'plus',
        'edit' => 'pen',
        'delete' => 'trash-can',
        'restore' => 'trash-arrow-up',
        'save' => 'floppy-disk',
        'cancel' => 'xmark',
        'close' => 'xmark',
        'dismiss' => 'xmark',
        'view' => 'eye',
        'filter' => 'filter',
        'apply' => 'check',
        'reset' => 'rotate-left',
        'refresh' => 'arrows-rotate',
        'download' => 'download',
        'upload' => 'upload',
        'export' => 'file-export',
        'csv' => 'file-csv',
        'print' => 'print',
        'copy' => 'copy',
        'link' => 'link',
        'external' => 'arrow-up-right-from-square',
        'back' => 'arrow-left',
        'next' => 'arrow-right',
        'previous' => 'arrow-left',
        'expand' => 'chevron-down',
        'collapse' => 'chevron-up',
        'more' => 'ellipsis',
        'menu' => 'bars',
        'sign-out' => 'arrow-right-from-bracket',
        'sign-in' => 'arrow-right-to-bracket',
        'archive' => 'box-archive',
        'activate' => 'toggle-on',
        'deactivate' => 'toggle-off',
        'approve' => 'check',
        'reject' => 'xmark',
        'assign' => 'user-plus',
        'reassign' => 'user-pen',
        'password' => 'key',
        'lock' => 'lock',
        'unlock' => 'lock-open',
        'pin' => 'thumbtack',
        'sort' => 'sort',
    ],

    // Routing and records (documents, tasks, workflow).
    'records' => [
        'received' => 'inbox',
        'forward' => 'share',
        'route' => 'share',
        'returned' => 'reply',
        'released' => 'paper-plane',
        'submit' => 'paper-plane',
        'acted' => 'stamp',
        'filed' => 'box-archive',
        'dispatched' => 'truck-fast',
        'review' => 'clipboard-check',
        'document' => 'file-lines',
        'task' => 'square-check',
        'pap' => 'clipboard-list',
        'activity' => 'bars-progress',
        'control-number' => 'hashtag',
        'attachment' => 'paperclip',
        'comment' => 'comment',
        'history' => 'clock-rotate-left',
        'person' => 'user',
        'assignee' => 'user',
        'team' => 'users',
        'due' => 'calendar-day',
        'date' => 'calendar',
        'time' => 'clock',
        'location' => 'location-dot',
        'priority' => 'flag',
        'qr' => 'qrcode',
        'workflow' => 'diagram-project',
        'stage' => 'list-ol',
        'money' => 'peso-sign',
    ],

    // Meta and feedback (flashes, empty states, status hints).
    'feedback' => [
        'success' => 'circle-check',
        'completed' => 'circle-check',
        'error' => 'circle-exclamation',
        'warning' => 'triangle-exclamation',
        'overdue' => 'triangle-exclamation',
        'info' => 'circle-info',
        'help' => 'circle-question',
        'pending' => 'hourglass-half',
        'in-progress' => 'spinner',
        'on-hold' => 'circle-pause',
        'cancelled' => 'circle-xmark',
        'empty' => 'inbox',
        'loading' => 'spinner',
        'check' => 'check',
        'up' => 'arrow-up',
        'down' => 'arrow-down',
    ],

];
