<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\Document;
use App\Models\DocumentAccessLog;
use App\Models\DocumentCategory;
use App\Models\DocumentLink;
use App\Models\DocumentRouting;
use App\Models\DocumentVersion;
use App\Models\Office;
use App\Models\OrganizationalUnit;
use App\Models\Pap;
use App\Models\Task;
use App\Models\User;
use App\Services\DocumentFileStore;
use App\Services\IdGenerator;
use App\Services\Impersonation;
use App\Services\PapScope;
use App\Services\WorkflowProgressService;
use App\Support\Like;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

/**
 * Document registry and tracking: logbooks, registration, detail page,
 * versions, linked records, file preview/download and the routing slip.
 * Routing actions live in DocumentRoutingController.
 *
 * Used by anyone with documents.view (every route in routes/documents.php
 * sits behind can:documents.view). Per-document access goes through
 * DocumentPolicy (view, update, delete, uploadVersion, link,
 * viewAccessLog), and lists use Document::visibleTo() so people only see
 * documents their place in the hierarchy allows.
 *
 * Collaborators: DocumentFileStore (local private disk first, then Google
 * Drive after commit), Document (control numbers, ownership, edit/delete
 * blockers), DocumentAccessLog (view/download/edit audit trail),
 * WorkflowProgressService and PapScope (whether a linked task or PAP may
 * be opened by the viewer).
 */
class DocumentController extends Controller
{
    /** Re-viewing within this many minutes does not add another "view" row. */
    private const VIEW_LOG_WINDOW_MINUTES = 5;

    /** MIME types the browser can show inline; anything else must be downloaded. */
    private const PREVIEWABLE = ['application/pdf', 'image/jpeg', 'image/png'];

    /** Inject the store that keeps document files locally and on Google Drive. */
    public function __construct(private DocumentFileStore $files) {}

    /* ------------------------------------------------------------------
     | Logbook
     * ------------------------------------------------------------------ */

    /**
     * Logbook for one classification (Incoming by default; ?classification=
     * picks another). Filters: search (literal match over code, numbers,
     * subject, sender/recipient, file name), category, status (a tracking
     * status, "open" or "overdue") and a date range. Lists only documents in
     * Document::visibleTo() for the viewer, newest first.
     *
     * Route: GET /documents (documents.index), documents.view. Returns the
     * "documents.index" view with open/overdue counts for the logbook.
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        $classification = in_array($request->query('classification'), Document::CLASSIFICATIONS, true)
            ? $request->query('classification')
            : 'Incoming';

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'category_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(array_merge(Document::STATUSES, ['open', 'overdue']))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        // Incoming documents are filed by the day they arrived; the other
        // logbooks by the date on the document. Rows without that date fall
        // back to the registration date in the filters below.
        $dateColumn = $classification === 'Incoming' ? 'date_received' : 'document_date';

        $base = Document::query()
            ->visibleTo($user)
            ->where('classification', $classification);

        $documents = (clone $base)
            ->with(['category', 'holderOffice', 'holderDivision', 'holderUnit', 'holderUser'])
            // What people type is matched literally ("50%" is not a wildcard).
            ->tap(fn ($query) => Like::whereAny($query, [
                'documents.document_code',
                'documents.document_number',
                'documents.subject',
                'documents.title',
                'documents.sender',
                'documents.recipient',
                'documents.original_name',
            ], $filters['search'] ?? null))
            ->when($filters['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->when($filters['status'] ?? null, function ($query, $status) {
                match ($status) {
                    'overdue' => $query->overdue(),
                    'open' => $query->whereIn('tracking_status', Document::OPEN_STATUSES),
                    default => $query->where('tracking_status', $status),
                };
            })
            ->when($filters['date_from'] ?? null, function ($query, $from) use ($dateColumn) {
                $query->where(function ($q) use ($from, $dateColumn) {
                    $q->whereDate($dateColumn, '>=', $from)
                        ->orWhere(fn ($w) => $w->whereNull($dateColumn)->whereDate('created_at', '>=', $from));
                });
            })
            ->when($filters['date_to'] ?? null, function ($query, $to) use ($dateColumn) {
                $query->where(function ($q) use ($to, $dateColumn) {
                    $q->whereDate($dateColumn, '<=', $to)
                        ->orWhere(fn ($w) => $w->whereNull($dateColumn)->whereDate('created_at', '<=', $to));
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        $counts = [
            'open' => (clone $base)->whereIn('tracking_status', Document::OPEN_STATUSES)->count(),
            'overdue' => (clone $base)->overdue()->count(),
        ];

        $categories = DocumentCategory::where('is_active', true)->orderBy('name')->get();

        return view('documents.index', [
            'documents' => $documents,
            'categories' => $categories,
            'classification' => $classification,
            'filters' => $filters,
            'counts' => $counts,
            'canRegister' => Gate::allows('create', Document::class),
            'driveConnected' => $this->files->driveConnected(),
        ]);
    }

    /**
     * There is no separate registration page: this URL sends the user to
     * the logbook with the registration dialog open for the requested
     * classification (Incoming when missing or unknown).
     *
     * Route: GET /documents/create (documents.create), documents.view.
     * Returns a redirect to documents.index?register=1.
     */
    public function create(Request $request)
    {
        $classification = $request->query('classification', 'Incoming');

        if (! in_array($classification, Document::CLASSIFICATIONS, true)) {
            $classification = 'Incoming';
        }

        // The registration form is a dialog on the logbook page.
        return redirect()->route('documents.index', [
            'classification' => $classification,
            'register' => 1,
        ]);
    }

    /* ------------------------------------------------------------------
     | Registration
     * ------------------------------------------------------------------ */

    /**
     * Register a document: issue its control number, record the first
     * routing hop at the registrant's own unit (section, else division,
     * sector or the person, per Document::ownershipFor()) and, when a scanned copy is
     * attached, version 1. The file is written to the private local disk
     * before the transaction and pushed to Google Drive only after commit;
     * if Drive fails the local copy is kept and a warning is flashed.
     *
     * Route: POST /documents (documents.store), documents.create (route
     * middleware and DocumentPolicy::create). Writes id_sequences
     * (control-number counter), documents, document_routings and, when a
     * file is attached, document_versions. Redirects to the detail page.
     */
    public function store(Request $request)
    {
        Gate::authorize('create', Document::class);

        $validated = $request->validate([
            'classification' => ['required', Rule::in(Document::CLASSIFICATIONS)],
            'document_number' => ['nullable', 'string', 'max:150'],
            'category_id' => [
                'required',
                'integer',
                Rule::exists('document_categories', 'id')->where('is_active', 1),
            ],
            'document_date' => ['nullable', 'date'],
            'date_received' => ['nullable', 'date', 'before_or_equal:today'],
            'subject' => ['required', 'string', 'max:500'],
            'sender' => ['nullable', 'required_if:classification,Incoming', 'string', 'max:255'],
            'recipient' => ['nullable', 'required_if:classification,Outgoing', 'string', 'max:255'],
            'scanned_copy' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:20480'],
        ], [
            'sender.required_if' => 'Enter who the document is from.',
            'recipient.required_if' => 'Enter who the document is addressed to.',
        ]);

        $user = $request->user();
        $file = $request->file('scanned_copy');

        // 1. Keep the file on the private disk first; Drive comes after commit.
        $stored = $file ? $this->files->storeLocal($file) : null;

        try {
            $document = $this->createWithControlNumber($validated, $user, $stored);
        } catch (Throwable $e) {
            $this->files->discardLocal($stored);
            throw $e;
        }

        // 2. After commit: try Google Drive; on failure the local copy stays.
        $notice = null;
        if ($file && ($version = $document->versions()->first())) {
            $notice = $this->files->pushToDrive($document, $version, $file);
        }

        return redirect()
            ->route('documents.show', $document)
            ->with('success', "Registered {$document->document_code}. Print the routing slip and attach it to the paper copy.")
            ->with('warning', $notice);
    }

    /**
     * Insert the document, its first routing hop and version 1 in one
     * transaction. The control-number counter row is locked for the whole
     * transaction and nextControlNumber() skips numbers already on file.
     * DB::transaction(..., 3) retries deadlocks / lock timeouts; the unique
     * catch below is a last resort only (e.g. a code inserted by another
     * process that bypasses the counter between our check and insert).
     *
     * @param  array<string, mixed>  $validated  validated input from store()
     * @param  array{path: string, original_name: string, mime_type: string, size: int}|null  $stored  file already on the local disk, or null
     *
     * @throws UniqueConstraintViolationException after five failed attempts
     */
    private function createWithControlNumber(array $validated, User $user, ?array $stored): Document
    {
        $attempts = 0;

        while (true) {
            try {
                return DB::transaction(function () use ($validated, $user, $stored) {
                    $now = now();
                    $ownership = Document::ownershipFor($user);
                    $code = Document::nextControlNumber($validated['classification'], $now, [
                        'division' => $ownership['owner_division_id'],
                    ]);

                    $document = Document::create(array_merge($ownership, [
                        'category_id' => $validated['category_id'],
                        'classification' => $validated['classification'],
                        'document_code' => $code,
                        'document_number' => $validated['document_number'] ?? null,
                        'subject' => $validated['subject'],
                        'title' => $validated['subject'],
                        'document_date' => $validated['document_date'] ?? null,
                        'date_received' => $validated['date_received']
                            ?? ($validated['classification'] === 'Incoming' ? $now->toDateString() : null),
                        'sender' => $validated['classification'] === 'Incoming' ? ($validated['sender'] ?? null) : null,
                        'recipient' => $validated['classification'] === 'Outgoing' ? ($validated['recipient'] ?? null) : null,
                        'uploaded_by' => $user->id,
                        // Legacy column; access is decided by the hierarchy rules.
                        'visibility' => 'Restricted',
                        'tracking_status' => Document::STATUS_RECEIVED,
                        'status_changed_at' => $now,
                    ]));

                    DocumentRouting::create([
                        'document_id' => $document->id,
                        'sequence' => 1,
                        'from_type' => null,
                        'to_type' => $ownership['holder_type'],
                        'to_office_id' => $ownership['holder_office_id'],
                        'to_division_id' => $ownership['holder_division_id'],
                        'to_unit_id' => $ownership['holder_unit_id'],
                        'to_user_id' => $ownership['holder_user_id'],
                        'action_requested' => $validated['classification'] === 'Digital' ? 'For filing' : 'For action',
                        'remarks' => null,
                        'routed_by' => $user->id,
                        'routed_at' => $now,
                        'received_by' => $user->id,
                        'received_at' => $now,
                        'status' => DocumentRouting::STATUS_RECEIVED,
                    ]);

                    if ($stored) {
                        DocumentVersion::create([
                            'document_id' => $document->id,
                            'version_no' => 1,
                            'file_path' => $stored['path'],
                            'original_name' => $stored['original_name'],
                            'mime_type' => $stored['mime_type'],
                            'file_size' => $stored['size'],
                            'change_notes' => 'Registered copy.',
                            'storage' => DocumentVersion::STORAGE_LOCAL,
                            'uploaded_by' => $user->id,
                            'created_at' => $now,
                        ]);

                        $document->forceFill([
                            'file_path' => $stored['path'],
                            'original_name' => $stored['original_name'],
                            'mime_type' => $stored['mime_type'],
                            'file_size' => $stored['size'],
                            'file_storage' => DocumentVersion::STORAGE_LOCAL,
                        ])->save();
                    }

                    return $document;
                }, 3);
            } catch (UniqueConstraintViolationException $e) {
                if (++$attempts >= 5) {
                    throw $e;
                }
            }
        }
    }

    /* ------------------------------------------------------------------
     | Edit and delete
     * ------------------------------------------------------------------ */

    /**
     * Edit the details. Who: DocumentPolicy::update (owning unit). When:
     * Document::editBlocker() (not Released / Filed). Every saved change is
     * written to document_access_logs as an "update" row with old -> new.
     * The control number and logbook (classification) never change.
     *
     * Route: PUT /documents/{document} (documents.update). Validation errors
     * go to the "edit" error bag. Redirects to the detail page (#history
     * when something changed).
     */
    public function update(Request $request, Document $document)
    {
        Gate::authorize('update', $document);

        if ($blocker = $document->editBlocker()) {
            return redirect()->route('documents.show', $document)->with('error', $blocker);
        }

        $isIncoming = $document->classification === 'Incoming';
        $isOutgoing = $document->classification === 'Outgoing';

        $validated = $request->validateWithBag('edit', [
            'category_id' => [
                'required',
                'integer',
                // The current category stays valid even if it was later deactivated.
                Rule::exists('document_categories', 'id')->where(fn ($q) => $q
                    ->where('is_active', 1)
                    ->orWhere('id', (int) $document->category_id)),
            ],
            'subject' => ['required', 'string', 'max:500'],
            'document_number' => ['nullable', 'string', 'max:150'],
            'sender' => [$isIncoming ? 'required' : 'nullable', 'string', 'max:255'],
            'recipient' => [$isOutgoing ? 'required' : 'nullable', 'string', 'max:255'],
            'document_date' => ['nullable', 'date'],
            'date_received' => [$isIncoming ? 'required' : 'nullable', 'date', 'before_or_equal:today'],
            'description' => ['nullable', 'string', 'max:2000'],
        ], [
            'date_received.required' => 'Enter the date the document was received.',
            'subject.required' => 'Enter the subject as written on the document.',
            'sender.required' => 'Enter who the document is from.',
            'recipient.required' => 'Enter who the document is addressed to.',
            'date_received.before_or_equal' => 'The date received cannot be in the future.',
        ]);

        $day = fn (?string $value) => $value ? Carbon::parse($value)->toDateString() : null;

        $fields = [
            'subject' => trim($validated['subject']),
            'category_id' => (int) $validated['category_id'],
            'document_number' => $validated['document_number'] ?? null,
            'document_date' => $day($validated['document_date'] ?? null),
            'description' => $validated['description'] ?? null,
        ];

        if ($isIncoming) {
            $fields['sender'] = $validated['sender'] ?? null;
            $fields['date_received'] = $day($validated['date_received']);
        }

        if ($isOutgoing) {
            $fields['recipient'] = $validated['recipient'] ?? null;
        }

        $changes = [];
        $blocker = null;

        DB::transaction(function () use ($document, $fields, $request, &$changes, &$blocker) {
            /** @var Document $locked */
            $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();

            // Re-check under the lock: a release/file may have landed meanwhile.
            if ($blocker = $locked->editBlocker()) {
                return;
            }

            $categoryNames = DocumentCategory::whereIn('id', array_filter([$locked->category_id, $fields['category_id']]))
                ->pluck('name', 'id');

            // Compare as strings with "" treated as null, so re-saving an
            // unchanged form records nothing. Categories are logged by name.
            foreach ($fields as $field => $new) {
                $old = $locked->getAttribute($field);
                $oldValue = $old instanceof \DateTimeInterface ? $old->format('Y-m-d') : ($old === '' ? null : $old);
                $newValue = $new === '' ? null : $new;

                if ((string) $oldValue === (string) $newValue) {
                    continue;
                }

                $changes[$field] = $field === 'category_id'
                    ? ['old' => $categoryNames[$oldValue] ?? null, 'new' => $categoryNames[$newValue] ?? null]
                    : ['old' => $oldValue, 'new' => $newValue];
            }

            if ($changes === []) {
                return;
            }

            $locked->fill($fields);
            // title mirrors subject (store() does the same).
            $locked->title = $fields['subject'];
            $locked->save();

            DocumentAccessLog::create([
                'document_id' => $locked->id,
                'user_id' => $request->user()->id,
                'action' => 'update',
                'changes' => $changes,
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        });

        if ($blocker) {
            return redirect()->route('documents.show', $document)->with('error', $blocker);
        }

        if ($changes === []) {
            return redirect()->route('documents.show', $document)->with('success', 'Nothing was changed, so nothing was recorded.');
        }

        $labels = collect(array_keys($changes))
            ->map(fn ($f) => mb_strtolower(DocumentAccessLog::FIELD_LABELS[$f] ?? $f))
            ->implode(', ');

        return redirect()
            ->to(route('documents.show', $document).'#history')
            ->with('success', "Saved changes to {$labels}. The edit is recorded in the document history.");
    }

    /**
     * Soft delete. Who: DocumentPolicy::delete (heads of the owning unit,
     * admins). When: Document::deleteBlocker() (still at its first hop,
     * not Released / Filed). The control number is never reissued:
     * nextControlNumber() skips numbers held by trashed rows too.
     *
     * Route: DELETE /documents/{document} (documents.destroy). Writes a
     * "delete" row to document_access_logs, then soft-deletes. Redirects to
     * the document's logbook, or back to the detail page when blocked.
     */
    public function destroy(Request $request, Document $document)
    {
        Gate::authorize('delete', $document);

        $code = $document->controlNumber();
        $classification = $document->classification;
        $blocker = null;

        DB::transaction(function () use ($document, $request, &$blocker) {
            /** @var Document $locked */
            $locked = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();

            // Checked under the lock: a routing action may have moved it on.
            if ($blocker = $locked->deleteBlocker()) {
                return;
            }

            DocumentAccessLog::create([
                'document_id' => $locked->id,
                'user_id' => $request->user()->id,
                'action' => 'delete',
                'changes' => [
                    'control_number' => ['old' => $locked->controlNumber(), 'new' => null],
                    'subject' => ['old' => $locked->displaySubject(), 'new' => null],
                ],
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            $locked->delete();
        });

        if ($blocker) {
            return redirect()->route('documents.show', $document)->with('error', $blocker);
        }

        return redirect()
            ->route('documents.index', ['classification' => $classification])
            ->with('success', "{$code} deleted. It no longer appears in the logbook, and its control number will not be issued again.");
    }

    /* ------------------------------------------------------------------
     | Detail
     * ------------------------------------------------------------------ */

    /**
     * Document detail page: details, routing history, versions, linked
     * records, edit history and (for heads) the access log. Logs a "view"
     * at most once per VIEW_LOG_WINDOW_MINUTES per user.
     *
     * Route: GET /documents/{document} (documents.show), DocumentPolicy::view.
     * Returns the "documents.show" view.
     */
    public function show(Request $request, Document $document)
    {
        Gate::authorize('view', $document);

        $this->logAccess($request, $document, 'view');

        return view('documents.show', $this->detailData($document, $request->user()));
    }

    /**
     * Everything the detail page needs. Also used by DocumentRoutingController
     * to re-render the page with a 422 when a transition is not allowed.
     *
     * Permission flags (canEdit, canAct, ...) are computed for $user, not
     * the request user, so the caller decides whose view is rendered.
     * Linked tasks and PAPs get a URL only when $user may open them.
     *
     * @param  array<string, mixed>  $extra  values that override the defaults (e.g. transitionError)
     * @return array<string, mixed> view data for "documents.show"
     */
    public function detailData(Document $document, User $user, array $extra = []): array
    {
        $document->load([
            'category',
            'uploader',
            'ownerOffice', 'ownerDivision', 'ownerUnit',
            'holderOffice', 'holderDivision', 'holderUnit', 'holderUser',
            'routings.fromOffice', 'routings.fromDivision', 'routings.fromUnit', 'routings.fromUser',
            'routings.toOffice', 'routings.toDivision', 'routings.toUnit', 'routings.toUser',
            'routings.routedBy', 'routings.receivedBy', 'routings.actedBy', 'routings.releasedBy',
            'routings.routedActingBy:id,name', 'routings.receivedActingBy:id,name', 'routings.actedActingBy:id,name', 'routings.releasedActingBy:id,name',
            'versions.uploader',
            'links',
        ]);

        // Inverse relation for effectiveMimeType() without one query per version.
        $document->versions->each->setRelation('document', $document);

        $canAct = Gate::forUser($user)->allows('act', $document);
        $canSeeLog = Gate::forUser($user)->allows('viewAccessLog', $document);

        $accessLogs = $canSeeLog
            ? $document->accessLogs()->with(['user:id,name', 'actingBy:id,name'])->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()
            : collect();

        $progress = app(WorkflowProgressService::class);

        $links = $document->links->map(function (DocumentLink $link) use ($user, $progress) {
            $related = $link->related();
            $key = $link->typeKey();
            $label = null;
            $code = null;
            $url = null;

            if ($related instanceof Task) {
                $code = MyWorkController::taskControlNo($related);
                $label = $related->title;
                $url = $progress->canOpenTask($user, $related) ? route('tasks.show', $related) : null;
            } elseif ($related instanceof Pap) {
                $code = $related->pap_code;
                $label = $related->name;
                // paps.show is scoped (PapScope), so only link when this user can open it.
                $url = Gate::forUser($user)->allows('paps.view') && app(PapScope::class)->canView($user, $related)
                    ? route('paps.show', $related)
                    : null;
            }

            return (object) [
                'id' => $link->id,
                'type' => $key === 'pap' ? 'PAP' : 'Task',
                'code' => $code,
                'label' => $label ?? 'Record no longer exists',
                'url' => $url,
                'missing' => $related === null,
                'linked_at' => $link->created_at,
            ];
        });

        $currentHop = $document->routings->sortByDesc('sequence')->first();

        $canEdit = Gate::forUser($user)->allows('update', $document);
        $canDelete = Gate::forUser($user)->allows('delete', $document);

        // Detail edits are part of the record, so every viewer sees them
        // (unlike the access log, which is for heads only).
        $history = $document->accessLogs()
            ->where('action', 'update')
            ->with(['user:id,name', 'actingBy:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return array_merge([
            'document' => $document,
            'currentHop' => $currentHop,
            'canEdit' => $canEdit,
            'editBlocker' => $canEdit ? $document->editBlocker() : null,
            'canDelete' => $canDelete,
            'deleteBlocker' => $canDelete ? $document->deleteBlocker() : null,
            'history' => $history,
            'editCategories' => $canEdit
                ? DocumentCategory::where('is_active', true)->orWhere('id', $document->category_id)->orderBy('name')->get()
                : collect(),
            'canAct' => $canAct,
            'canUploadVersion' => Gate::forUser($user)->allows('uploadVersion', $document),
            'canLink' => Gate::forUser($user)->allows('link', $document),
            'canSeeLog' => $canSeeLog,
            'accessLogs' => $accessLogs,
            'links' => $links,
            'routeTargets' => $canAct && $document->allows('route') ? $this->routeTargets() : null,
            'actionsRequested' => DocumentRouting::ACTIONS_REQUESTED,
            'driveConnected' => $this->files->driveConnected(),
            'transitionError' => null,
        ], $extra);
    }

    /**
     * Options for the Route form: active sections, divisions, sectors and
     * people, keyed "type:id" (the format DocumentRoutingController::route()
     * validates).
     *
     * @return array<string, array<string, string>> group label => [target key => option text]
     */
    private function routeTargets(): array
    {
        return [
            'Sections' => OrganizationalUnit::with('division:id,code,name')->where('is_active', true)->orderBy('name')->get()
                ->mapWithKeys(fn ($u) => ['unit:'.$u->id => $u->name.($u->division?->code ? ' ('.$u->division->code.')' : '')])->all(),
            'Divisions' => Division::where('is_active', true)->orderBy('name')->get()
                ->mapWithKeys(fn ($d) => ['division:'.$d->id => $d->name])->all(),
            'Sectors' => Office::where('is_active', true)->orderBy('name')->get()
                ->mapWithKeys(fn ($o) => ['office:'.$o->id => $o->name])->all(),
            'People' => User::with('organizationalUnit:id,name')->where('is_active', true)->orderBy('name')->get()
                ->mapWithKeys(fn ($p) => ['user:'.$p->id => $p->name.($p->organizationalUnit ? ' · '.$p->organizationalUnit->name : '')])->all(),
        ];
    }

    /* ------------------------------------------------------------------
     | Routing slip
     * ------------------------------------------------------------------ */

    /**
     * Printable routing slip for the paper copy, with a QR code that opens
     * the detail page. Logs a "slip" access (same de-duplication as views).
     *
     * Route: GET /documents/{document}/slip (documents.slip),
     * DocumentPolicy::view. Returns the "documents.slip" view.
     */
    public function slip(Request $request, Document $document)
    {
        Gate::authorize('view', $document);

        $document->load(['category', 'ownerOffice', 'ownerDivision', 'ownerUnit', 'uploader']);

        $url = route('documents.show', $document);

        $qr = (new PngWriter)->write(new QrCode(
            data: $url,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: 220,
            margin: 6,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
            foregroundColor: new Color(16, 44, 32),
            backgroundColor: new Color(255, 255, 255)
        ));

        $this->logAccess($request, $document, 'slip');

        return view('documents.slip', [
            'document' => $document,
            'detailUrl' => $url,
            'qrDataUri' => $qr->getDataUri(),
            // 6 rows keep the slip on one A5 sheet even with a long subject.
            'blankRows' => 6,
        ]);
    }

    /* ------------------------------------------------------------------
     | Files
     * ------------------------------------------------------------------ */

    /**
     * Show a version's file inline in the browser (latest version, or
     * ?version=<id>). Only PDF, JPEG and PNG; other types get 415.
     *
     * Route: GET /documents/{document}/preview (documents.preview),
     * DocumentPolicy::view. Reads the file from local disk or Google Drive
     * and logs every "preview". 404 when no file is attached.
     */
    public function preview(Request $request, Document $document)
    {
        Gate::authorize('view', $document);

        $version = $this->resolveVersion($request, $document);

        abort_unless($version, 404, 'No file is attached to this document.');

        abort_unless(
            in_array($version->effectiveMimeType(), self::PREVIEWABLE, true),
            415,
            'This file type cannot be previewed. Download it instead.'
        );

        return $this->sendFile($request, $document, $version, HeaderUtils::DISPOSITION_INLINE, 'preview');
    }

    /**
     * Download one version's file as an attachment.
     *
     * Route: GET /documents/{document}/versions/{version}/download
     * (documents.versions.download), DocumentPolicy::view. Logs every
     * "download".
     */
    public function download(Request $request, Document $document, DocumentVersion $version)
    {
        Gate::authorize('view', $document);

        // The version must belong to this document; otherwise a viewer of
        // one document could fetch another document's file by id.
        abort_unless((int) $version->document_id === (int) $document->id, 404);

        return $this->sendFile($request, $document, $version, HeaderUtils::DISPOSITION_ATTACHMENT, 'download');
    }

    /**
     * Upload a new version of the document's file (PDF/JPG/PNG, 20 MB).
     * Same local-first, Drive-after-commit flow as store(); the document
     * row's file fields are updated to the new version.
     *
     * Route: POST /documents/{document}/versions (documents.versions.store),
     * DocumentPolicy::uploadVersion. Writes document_versions and documents.
     * Redirects to the detail page (#versions).
     */
    public function storeVersion(Request $request, Document $document)
    {
        Gate::authorize('uploadVersion', $document);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:20480'],
            'change_notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'file.required' => 'Choose the file for the new version.',
        ]);

        $file = $request->file('file');
        $stored = $this->files->storeLocal($file);

        try {
            $version = DB::transaction(function () use ($document, $stored, $validated, $request) {
                // Lock the document row so two uploads cannot take the same number.
                Document::whereKey($document->id)->lockForUpdate()->first();

                $next = (int) DocumentVersion::where('document_id', $document->id)->max('version_no') + 1;

                $version = DocumentVersion::create([
                    'document_id' => $document->id,
                    'version_no' => $next,
                    'file_path' => $stored['path'],
                    'original_name' => $stored['original_name'],
                    'mime_type' => $stored['mime_type'],
                    'file_size' => $stored['size'],
                    'change_notes' => $validated['change_notes'] ?? null,
                    'storage' => DocumentVersion::STORAGE_LOCAL,
                    'uploaded_by' => $request->user()->id,
                    'created_at' => now(),
                ]);

                $this->files->syncDocument($document, $version);

                return $version;
            }, 3);
        } catch (Throwable $e) {
            $this->files->discardLocal($stored);
            throw $e;
        }

        $notice = $this->files->pushToDrive($document, $version, $file);

        return redirect()
            ->to(route('documents.show', $document).'#versions')
            ->with('success', "Version {$version->version_no} uploaded.")
            ->with('warning', $notice);
    }

    /* ------------------------------------------------------------------
     | Linked records
     * ------------------------------------------------------------------ */

    /**
     * Link the document to a task or PAP. The record may be picked from the
     * live-search list or typed as a task number / PAP code; in every case
     * the user must be able to open it (canOpenTask, or paps.view plus
     * PapScope). Linking the same record twice is a no-op.
     *
     * Route: POST /documents/{document}/links (documents.links.store),
     * DocumentPolicy::link. Writes document_links. Redirects to the detail
     * page (#links); validation errors also return there.
     */
    public function storeLink(Request $request, Document $document, WorkflowProgressService $progress)
    {
        Gate::authorize('link', $document);

        // A record picked from a live-search list (task_id / pap_id), or a
        // number typed by hand (reference).
        $validated = $request->validate([
            'task_id' => ['nullable', 'integer'],
            'pap_id' => ['nullable', 'integer'],
            'reference' => ['required_without_all:task_id,pap_id', 'nullable', 'string', 'max:60'],
        ], [
            'reference.required_without_all' => 'Choose a task or PAP, or type a task number ('.IdGenerator::example(IdGenerator::TASK).') or a PAP code.',
        ]);

        $user = $request->user();
        $canOpenPap = fn (?Pap $pap) => $pap && Gate::allows('paps.view') && app(PapScope::class)->canView($user, $pap);
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message])
            ->redirectTo(route('documents.show', $document).'#links');

        $type = null;
        $relatedId = null;

        if (filled($validated['task_id'] ?? null)) {
            $task = Task::find($validated['task_id']);

            if (! $task || ! $progress->canOpenTask($user, $task)) {
                $fail('task_id', 'That task was not found, or you cannot open it.');
            }

            [$type, $relatedId] = ['task', $task->id];
        } elseif (filled($validated['pap_id'] ?? null)) {
            $pap = Pap::find($validated['pap_id']);

            if (! $canOpenPap($pap)) {
                $fail('pap_id', 'That PAP was not found, or you cannot open it.');
            }

            [$type, $relatedId] = ['pap', $pap->id];
        } else {
            $reference = trim($validated['reference']);

            // A task number in any format set in Settings > Numbering, "#12" or a bare id.
            $taskIds = Task::idsMatchingCode($reference);

            if (preg_match('/^#?(\d+)$/', $reference, $m)) {
                $taskIds[] = (int) $m[1];
            }

            // A typed value can match several tasks; take the first the user may open.
            if ($taskIds !== []) {
                $task = Task::whereKey($taskIds)->get()
                    ->first(fn (Task $task) => $progress->canOpenTask($user, $task));

                if ($task) {
                    [$type, $relatedId] = ['task', $task->id];
                }
            }

            // A bare number is only ever a task id, never a PAP code.
            if (! $type && ! preg_match('/^#?\d+$/', $reference)) {
                $codes = IdGenerator::codesFor($reference, [IdGenerator::PAP]);
                $pap = Pap::whereIn(DB::raw('UPPER(pap_code)'), $codes)->first();

                if ($canOpenPap($pap)) {
                    [$type, $relatedId] = ['pap', $pap->id];
                }
            }

            if (! $type) {
                $fail('reference', "No task or PAP you can open matches \"{$reference}\".");
            }
        }

        DocumentLink::firstOrCreate(
            ['document_id' => $document->id, 'related_type' => $type, 'related_id' => $relatedId],
            ['created_at' => now()]
        );

        return redirect()
            ->to(route('documents.show', $document).'#links')
            ->with('success', 'Record linked.');
    }

    /**
     * Remove a task/PAP link from the document.
     *
     * Route: DELETE /documents/{document}/links/{link}
     * (documents.links.destroy), DocumentPolicy::link. Deletes the
     * document_links row and redirects to the detail page (#links).
     */
    public function destroyLink(Document $document, DocumentLink $link)
    {
        Gate::authorize('link', $document);

        // The policy check is on {document}, so the link must belong to it.
        abort_unless((int) $link->document_id === (int) $document->id, 404);

        $link->delete();

        return redirect()
            ->to(route('documents.show', $document).'#links')
            ->with('success', 'Link removed.');
    }

    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    /**
     * The version to preview: ?version=<id> (only among this document's
     * versions), else the latest one, else an unsaved stand-in built from
     * the document's own file fields for rows that predate versions. Null
     * when there is no file at all.
     */
    private function resolveVersion(Request $request, Document $document): ?DocumentVersion
    {
        if ($request->filled('version')) {
            return DocumentVersion::where('document_id', $document->id)
                ->whereKey((int) $request->query('version'))
                ->first();
        }

        $latest = $document->versions()->first();

        if ($latest) {
            return $latest;
        }

        // Legacy rows: a Drive file on the document with no version row.
        if ($document->file_path) {
            return new DocumentVersion([
                'document_id' => $document->id,
                'version_no' => 1,
                'file_path' => $document->file_path,
                'original_name' => $document->original_name,
                'mime_type' => $document->mime_type,
                'file_size' => $document->file_size,
                'storage' => $document->file_storage ?: DocumentVersion::STORAGE_DRIVE,
            ]);
        }

        return null;
    }

    /**
     * Stream a version's bytes (local disk or Google Drive) with safe
     * headers: nosniff, no caching, and a sanitised filename. Each
     * successful read is logged (force: true, no de-duplication window).
     * When the file cannot be read, nothing is logged and the user is
     * redirected to the detail page with a message saying where the file
     * lives.
     *
     * @param  string  $disposition  HeaderUtils::DISPOSITION_INLINE or DISPOSITION_ATTACHMENT
     * @param  string  $action  access-log action ("preview" or "download")
     */
    private function sendFile(Request $request, Document $document, DocumentVersion $version, string $disposition, string $action)
    {
        try {
            $contents = $this->files->contents($version);
        } catch (Throwable $e) {
            report($e);

            $message = $version->isLocal()
                ? 'The file could not be read from the BROMS server.'
                : 'The file is stored on Google Drive, which could not be reached. Check the Drive connection and try again.';

            return redirect()->route('documents.show', $document)->with('error', $message);
        }

        $this->logAccess($request, $document, $action, force: true);

        return Response::make($contents, 200, [
            'Content-Type' => $version->effectiveMimeType() ?: 'application/octet-stream',
            'Content-Disposition' => $this->contentDisposition($disposition, $version->original_name),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Write a document_access_logs row. Unless $force, a repeat of the same
     * action by the same user (and same acting administrator) within
     * VIEW_LOG_WINDOW_MINUTES is skipped, so page reloads do not flood the
     * log. File previews and downloads pass $force: each one is recorded.
     */
    private function logAccess(Request $request, Document $document, string $action, bool $force = false): void
    {
        $userId = $request->user()?->id;
        // A view by an administrator acting as the person and the person's
        // own view are separate entries, so neither hides the other.
        $actingBy = Impersonation::actorId();

        if (! $force) {
            $recent = DocumentAccessLog::where('document_id', $document->id)
                ->where('user_id', $userId)
                ->where('action', $action)
                ->when($actingBy === null, fn ($q) => $q->whereNull('acting_by'), fn ($q) => $q->where('acting_by', $actingBy))
                ->where('created_at', '>=', now()->subMinutes(self::VIEW_LOG_WINDOW_MINUTES))
                ->exists();

            if ($recent) {
                return;
            }
        }

        DocumentAccessLog::create([
            'document_id' => $document->id,
            'user_id' => $userId,
            'action' => $action,
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);
    }

    /**
     * Build a safe Content-Disposition header value (UTF-8 filename with
     * an ASCII fallback).
     */
    private function contentDisposition(string $disposition, ?string $filename): string
    {
        $filename = ($filename !== null && $filename !== '')
            ? str_replace(['/', '\\'], '-', $filename)
            : 'download';

        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? '';
        $fallback = str_replace(['%', '"', '/', '\\'], '_', $fallback);

        if ($fallback === '') {
            $fallback = 'download';
        }

        return HeaderUtils::makeDisposition($disposition, $filename, $fallback);
    }
}
