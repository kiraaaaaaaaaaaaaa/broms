<?php

namespace App\Http\Controllers;

use App\Models\BudgetAllocation;
use App\Models\BudgetAuditLog;
use App\Models\BudgetTransaction;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\OutputCategory;
use App\Models\Pap;
use App\Models\PapActivity;
use App\Models\PapStatus;
use App\Models\Program;
use App\Models\Task;
use App\Models\User;
use App\Services\GoogleDriveService;
use App\Services\IdGenerator;
use App\Services\PapScope;
use App\Services\ReportService;
use App\Services\WorkflowProgressService;
use App\Support\Like;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * PAP Management: the PAP list (/pap-management), the PAP page with its
 * tabs (overview, activities, tasks, linked documents, budget, history),
 * PAP create / edit / delete, linking logbook documents to a PAP, and the
 * PAP's budget ledger (budget lines, obligations and disbursements).
 * Routes live in routes/monitoring.php.
 *
 * Route middleware checks the permission (paps.view,
 * paps.create, paps.update, paps.delete); this controller checks the
 * organisational scope with PapScope:
 *   - view:   PapScope::paps() (admins all, Sector Head sector, Division
 *             Head division, Supervisor section, others own/assigned)
 *   - manage: PapScope::canManage() (admins all, Sector Head sector,
 *             others own division)
 *
 * Collaborators: IdGenerator (PAP codes), GoogleDriveService (PAP Drive
 * folders), WorkflowProgressService (which tasks a viewer may open),
 * ReportService (linked documents, peso formatting) and BudgetAuditLog
 * (every budget line / ledger entry change is logged).
 */
class PapController extends Controller
{
    /** @param  PapScope  $scope  Organisational scope rules for viewing and managing PAPs. */
    public function __construct(private PapScope $scope) {}

    /**
     * GET /pap-management (paps.index, can:paps.view). Paginated list of the
     * PAPs in the user's scope, with search and fiscal year / division /
     * status filters, plus the options for the "New PAP" form.
     *
     * @return View paps.index
     */
    public function index(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        $query = $this->scope->paps($user)->with([
            'fiscalYear',
            'division',
            'fundSource',
            'program',
            'focalUser',
            'status',
        ])->withCount([
            'activities',
            'tasks',
        ]);

        // Name, PAP code or description; "50%" or "a_b" match literally.
        Like::whereAny($query, ['paps.name', 'paps.pap_code', 'paps.description'], $request->query('search'));

        if (is_scalar($request->query('fiscal_year_id')) && ctype_digit((string) $request->query('fiscal_year_id'))) {
            $query->where('paps.fiscal_year_id', (int) $request->query('fiscal_year_id'));
        }

        if (is_scalar($request->query('division_id')) && ctype_digit((string) $request->query('division_id'))) {
            $query->where('paps.division_id', (int) $request->query('division_id'));
        }

        if (is_scalar($request->query('status_id')) && ctype_digit((string) $request->query('status_id'))) {
            $query->where('paps.status_id', (int) $request->query('status_id'));
        }

        $paps = $query
            ->orderByDesc('created_at')
            ->paginate($this->perPage($request))
            ->withQueryString();

        $canCreate = Gate::allows('paps.create');

        // The "next code" hint is only shown when it cannot depend on the
        // Division or Fiscal year chosen in the form ({DIV} / {FY}); the hint
        // is static, so it would otherwise name the wrong code.
        $papTemplate = IdGenerator::settings(IdGenerator::PAP)['template'];
        $hintIsExact = ! str_contains($papTemplate, '{DIV}') && ! str_contains($papTemplate, '{FY}');

        return view('paps.index', array_merge($this->formOptions($user), [
            'paps' => $paps,
            'canCreate' => $canCreate,
            'nextPapCode' => $canCreate && $hintIsExact ? IdGenerator::peek(IdGenerator::PAP) : null,
            'canViewActivities' => Gate::allows('activities.view'),
            'hasFilters' => collect(['search', 'fiscal_year_id', 'division_id', 'status_id'])
                ->contains(fn ($key) => filled($request->query($key))),
        ]));
    }

    /**
     * POST /pap-management (paps.store, can:paps.create). Creates a PAP in a
     * division the user may manage, assigns its code from Settings >
     * Numbering (unless an administrator overrides it), then creates its
     * Google Drive folders. A Drive failure does not undo the PAP; the user
     * gets a warning instead.
     *
     * @return RedirectResponse to the new PAP's page
     */
    public function store(Request $request, GoogleDriveService $googleDrive)
    {
       
        /** @var User $user */
        $user = Auth::user();


   

    $validated = $request->all();



    $approvedStatus = PapStatus::where('name', 'Approved')->firstOrFail();

    $validated['status_id'] = $approvedStatus->id;

   

        // The PAP code comes from Settings > Numbering, unless an
        // administrator ticked "Override automatic code" and typed one.
        // validatePap() only returns pap_code in that case.
        $override = $this->canSetPapCode($user) && filled($validated['pap_code'] ?? null);
      
      
    
        if (! $override) {
            unset($validated['pap_code']);
        }

        // The code is drawn inside the transaction: the counter row stays
        // locked until the PAP is saved, and a failed insert rolls the
        // counter back instead of leaving a gap.
        $pap = DB::transaction(function () use ($validated, $override) {
            if (! $override) {
                $validated['pap_code'] = IdGenerator::next(IdGenerator::PAP, [
                    'division' => $validated['division_id'],
                    'fiscal_year' => FiscalYear::whereKey($validated['fiscal_year_id'])->value('year'),
                ]);
            }

            

            return Pap::create($validated);
        });

        try {
            $googleDrive->ensurePapSubfolders($pap);

            return redirect()
                ->route('paps.show', $pap)
                ->with('success', "{$pap->pap_code} saved. Google Drive folders created.");
        } catch (Throwable $e) {
            report($e);

            return redirect()
                ->route('paps.show', $pap)
                ->with('warning', "{$pap->pap_code} saved. Google Drive folders were not created because the central Drive connection is not available; an administrator can create them later from Google Drive settings.");
        }
    }

    /**
     * GET /paps/{pap} (paps.show, can:paps.view + PapScope::canView). The PAP
     * page: details, activities, tasks (with ?task_status / ?task_q
     * filters), linked documents, physical and financial progress, the
     * budget ledger with its last 25 change-log rows, and the history tab.
     * Edit / delete / budget controls are shown only to users who may manage
     * the PAP and hold the matching permission.
     *
     * @return View paps.show
     */
    public function show(Request $request, Pap $pap, WorkflowProgressService $workflow, ReportService $reports)
    {
        /** @var User $user */
        $user = Auth::user();

        abort_unless($this->scope->canView($user, $pap), 403, 'This PAP is outside your sector, division or section.');

        // Everything the tabs need, loaded once (no query per row).
        $pap->load([
            'fiscalYear',
            'division',
            'fundSource',
            'program',
            'outputCategory',
            'focalUser',
            'status',

            'activities.focalPerson',
            'activities.creator',
            'activities.tasks.status',
            'activities.tasks.reviews',

            'tasks.activity',
            'tasks.assignee',
            'tasks.assignments',
            'tasks.creator',
            'tasks.status',
            'tasks.reviews',
            'tasks.routings',

            'budgetAllocations.fundSource',
            'budgetAllocations.transactions.creator',
        ]);

        $canManage = $this->scope->canManage($user, $pap);
        $canUpdate = $canManage && Gate::allows('paps.update');
        $canDelete = $canManage && Gate::allows('paps.delete');

        // Tasks link only when the viewer may open them (assignee, reviewer,
        // creator or a head in scope); the rest show as text.
        $pap->tasks->each(fn ($task) => $task->setRelation('pap', $pap));
        $openableTaskIds = $pap->tasks
            ->filter(fn ($task) => $workflow->canOpenTask($user, $task))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // Every linked document (no cap): the tab pages them in the browser,
        // so the count is true and every direct link can be unlinked here.
        $linkedDocuments = $reports->linkedDocuments($user, $pap, $pap->tasks->pluck('id')->all(), limit: null);

        // Documents linked to the PAP itself (not only through a task) can be
        // unlinked here by people who may link that document. linkVisible is
        // DocumentPolicy::link without its visibility query: these documents
        // already came through visibleTo($user).
        $directLinks = DocumentLink::whereIn('related_type', ['pap', Pap::class])
            ->where('related_id', $pap->id)
            ->pluck('document_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $unlinkableDocumentIds = $linkedDocuments
            ->filter(fn (Document $document) => in_array((int) $document->id, $directLinks, true)
                && Gate::allows('linkVisible', $document))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $budgetAudit = BudgetAuditLog::where('pap_id', $pap->id)
            ->with(['user:id,name', 'actingBy:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        // Tasks tab filters (?task_status=open|overdue|completed, ?task_q=).
        $taskFilters = [
            'status' => in_array($request->query('task_status'), ['open', 'overdue', 'completed'], true) ? $request->query('task_status') : '',
            'q' => is_string($request->query('task_q')) ? trim(mb_substr($request->query('task_q'), 0, 100)) : '',
        ];

        return view('paps.show', [
            'pap' => $pap,
            'openableTaskIds' => $openableTaskIds,
            'canViewActivities' => Gate::allows('activities.view'),
            'canCreateActivity' => Gate::allows('activities.create') && $this->scope->canManage($user, $pap),
            'canCreateTask' => Gate::allows('tasks.create'),
            'linkedDocuments' => $linkedDocuments,
            'canLinkDocuments' => Gate::allows('viewAny', Document::class),
            'unlinkableDocumentIds' => $unlinkableDocumentIds,
            'physical' => $this->physicalProgress($pap),
            'financial' => $this->financialProgress($pap),
            'canUpdate' => $canUpdate,
            'canDelete' => $canDelete,
            'deleteBlocker' => $canDelete ? $this->deleteBlocker($pap) : null,
            'fundSources' => $canUpdate ? FundSource::where('is_active', true)->orderBy('name')->get() : collect(),
            'expenseClasses' => BudgetAllocation::EXPENSE_CLASSES,
            'transactionTypes' => BudgetTransaction::TYPES,
            'budgetAudit' => $budgetAudit,
            'taskFilters' => $taskFilters,
            'filteredTasks' => $this->filterTasks($pap, $taskFilters),
            'history' => $this->papHistory($pap, $budgetAudit),
        ]);
    }

    /**
     * Link a logbook document to this PAP from the PAP page (Linked
     * documents tab). Same rules as linking from the document page
     * (DocumentController::storeLink): the viewer may link that document
     * (DocumentPolicy::link) and may open this PAP (PapScope).
     *
     * POST /paps/{pap}/documents (paps.documents.link, can:paps.view and
     * can:documents.view). Writes a document_links row (idempotent: an
     * existing link is reported, not duplicated) and redirects back to the
     * Linked documents tab.
     *
     * @throws ValidationException when the document is not visible to the user or cannot be linked by them
     */
    public function linkDocument(Request $request, Pap $pap)
    {
        /** @var User $user */
        $user = Auth::user();

        abort_unless($this->scope->canView($user, $pap), 403, 'This PAP is outside your sector, division or section.');

        $back = route('paps.show', ['pap' => $pap, 'tab' => 'documents']).'#tab-documents';

        $validated = $request->validate([
            'document_id' => ['required', 'integer'],
        ], [
            'document_id.required' => 'Choose a document to link.',
        ]);

        $document = Document::query()->visibleTo($user)->find($validated['document_id']);

        // Same message for "not found" and "not allowed", so the form does
        // not reveal whether a hidden document id exists.
        if (! $document || ! Gate::allows('link', $document)) {
            throw ValidationException::withMessages([
                'document_id' => 'That document was not found, or you cannot link it. Only the office holding a document (or staff who may update documents) can link it.',
            ])->redirectTo($back);
        }

        $link = DocumentLink::firstOrCreate(
            ['document_id' => $document->id, 'related_type' => 'pap', 'related_id' => $pap->id],
            ['created_at' => now()]
        );

        return redirect()->to($back)->with('success', $link->wasRecentlyCreated
            ? $document->controlNumber().' linked to '.$pap->pap_code.'.'
            : $document->controlNumber().' was already linked to '.$pap->pap_code.'.');
    }

    /**
     * Remove a document's direct link to this PAP (links through tasks stay).
     *
     * DELETE /paps/{pap}/documents/{document} (paps.documents.unlink,
     * can:paps.view and can:documents.view, plus PapScope::canView and
     * DocumentPolicy::link). Deletes the document_links row(s); 404 when the
     * document was not linked directly. Redirects to the Linked documents tab.
     */
    public function unlinkDocument(Pap $pap, Document $document)
    {
        /** @var User $user */
        $user = Auth::user();

        abort_unless($this->scope->canView($user, $pap), 403, 'This PAP is outside your sector, division or section.');
        abort_unless(Gate::allows('link', $document), 403, 'You cannot change the links of this document.');

        // related_type is normally the short key "pap", but rows written with
        // the full class name are also valid (see DocumentLink).
        $deleted = DocumentLink::where('document_id', $document->id)
            ->whereIn('related_type', ['pap', Pap::class])
            ->where('related_id', $pap->id)
            ->delete();

        abort_if($deleted === 0, 404);

        return redirect()
            ->to(route('paps.show', ['pap' => $pap, 'tab' => 'documents']).'#tab-documents')
            ->with('success', $document->controlNumber().' is no longer linked to '.$pap->pap_code.'.');
    }

    /**
     * The PAP's tasks after the Tasks tab filters (already-loaded tasks, no query).
     * "open" counts active and On Hold tasks; "overdue" is active tasks past
     * their due date; the text filter matches title, control number and
     * assignee name.
     *
     * @param  array{status: string, q: string}  $filters
     * @return Collection<int, Task>
     */
    private function filterTasks(Pap $pap, array $filters)
    {
        $active = WorkflowProgressService::ACTIVE_STATUSES;
        $needle = mb_strtolower($filters['q']);

        return $pap->tasks
            ->filter(function ($task) use ($filters, $active, $needle) {
                $status = $task->status?->name;

                $statusOk = match ($filters['status']) {
                    'open' => in_array($status, $active, true) || $status === 'On Hold',
                    'overdue' => $task->due_date && $task->due_date->lt(today()) && in_array($status, $active, true),
                    'completed' => $status === 'Completed',
                    default => true,
                };

                if (! $statusOk) {
                    return false;
                }

                if ($needle === '') {
                    return true;
                }

                return str_contains(mb_strtolower($task->title.' '.$task->controlNumber().' '.($task->assignee?->name ?? '')), $needle);
            })
            ->values();
    }

    /**
     * History tab: what happened to this PAP, newest first. Built from what
     * is already loaded: the record itself, its activities and tasks, and
     * the budget change log.
     *
     * @param  Collection<int, BudgetAuditLog>  $budgetAudit  the change-log rows already loaded for the budget tab
     * @return Collection<int, array{at: ?Carbon, who: ?string, action: string, detail: ?string}>
     */
    private function papHistory(Pap $pap, $budgetAudit)
    {
        $people = User::whereIn('id', array_filter([$pap->created_by, $pap->updated_by]))->pluck('name', 'id');

        $entries = collect([[
            'at' => $pap->created_at,
            'who' => $people[$pap->created_by] ?? null,
            'action' => 'PAP recorded',
            'detail' => $pap->pap_code,
        ]]);

        if ($pap->updated_at && $pap->created_at && $pap->updated_at->gt($pap->created_at)) {
            $entries->push([
                'at' => $pap->updated_at,
                'who' => $people[$pap->updated_by] ?? null,
                'action' => 'PAP details last changed',
                'detail' => null,
            ]);
        }

        foreach ($pap->activities as $activity) {
            $entries->push([
                'at' => $activity->created_at,
                'who' => $activity->creator?->name,
                'action' => 'Activity added',
                'detail' => $activity->title,
            ]);
        }

        foreach ($pap->tasks as $task) {
            $entries->push([
                'at' => $task->created_at,
                'who' => $task->creator?->name,
                'action' => 'Task created',
                'detail' => $task->controlNumber().' · '.$task->title,
            ]);
        }

        foreach ($budgetAudit as $log) {
            $entries->push([
                'at' => $log->created_at,
                // "Admin X (acting as Y)" for changes made while acting.
                'who' => $log->user ? $log->actorName() : null,
                'action' => 'Budget: '.$log->actionLabel().' '.$log->recordLabel(),
                'detail' => $log->label,
            ]);
        }

        return $entries
            ->filter(fn ($entry) => $entry['at'] !== null)
            ->sortByDesc(fn ($entry) => $entry['at']->getTimestamp())
            ->values();
    }

    /**
     * GET /paps/{pap}/edit (paps.edit, can:paps.update + PapScope::canManage).
     * The PAP edit form, with the same dropdown options as the create form.
     *
     * @return View paps.edit
     */
    public function edit(Pap $pap)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeManage($user, $pap);

        $pap->load(['fiscalYear', 'status']);

        return view('paps.edit', array_merge($this->formOptions($user), [
            'pap' => $pap,
        ]));
    }

    /**
     * PUT /paps/{pap} (paps.update, can:paps.update + PapScope::canManage).
     * Saves the PAP details; when the fiscal year changes, the PAP's budget
     * lines move with it.
     *
     * @return RedirectResponse to the PAP page
     */
    public function update(Request $request, Pap $pap)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeManage($user, $pap);

        // Only administrators may change the code (validatePap leaves it out
        // for everyone else, so a submitted pap_code is ignored).
        $validated = $this->validatePap($request, $user, $pap);
        $validated['updated_by'] = $user->id;

        DB::transaction(function () use ($pap, $validated) {
            $pap->update($validated);

            // Budget lines carry the PAP's fiscal year (set in storeAllocation);
            // keep them with the PAP so Budget Utilization still finds them.
            if ($pap->wasChanged('fiscal_year_id')) {
                $pap->budgetAllocations()->update(['fiscal_year_id' => $pap->fiscal_year_id]);
            }
        });

        return redirect()
            ->route('paps.show', $pap)
            ->with('success', "{$pap->pap_code} updated.");
    }

    /**
     * Soft delete. Refused while the PAP still has tasks or recorded
     * obligations/disbursements, because deleting would hide their review
     * history and financial records from every list and report.
     *
     * DELETE /paps/{pap} (paps.destroy, can:paps.delete + PapScope::canManage).
     * Soft-deletes the PAP and its remaining activities, records who deleted
     * it in updated_by, and redirects to the PAP list (or back to the PAP
     * page with the blocker message).
     */
    public function destroy(Pap $pap)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeManage($user, $pap);

        if ($blocker = $this->deleteBlocker($pap)) {
            return redirect()
                ->route('paps.show', $pap)
                ->with('error', $blocker);
        }

        // The blocker guarantees no tasks and no obligations/disbursements, so
        // the remaining activities (no tasks) go with the PAP; otherwise they
        // would stay live as orphans in activity lists, calendar and dashboard.
        DB::transaction(function () use ($pap, $user) {
            $pap->activities()->get()->each->delete();
            $pap->forceFill(['updated_by' => $user->id])->save();
            $pap->delete();
        });

        return redirect()
            ->route('paps.index')
            ->with('success', "{$pap->pap_code} deleted. It no longer appears in PAP lists or reports; an administrator can restore it from the database if needed.");
    }

    /* ------------------------------------------------------------------
     | Budget
     * ------------------------------------------------------------------ */

    /**
     * POST /paps/{pap}/budget-allocations (paps.budget-allocations.store,
     * can:paps.update + PapScope::canManage). Adds a budget line
     * (budget_allocations) under the PAP's fiscal year and logs it in
     * budget_audit_logs. Errors use the "allocation" bag; the redirect lands
     * on the PAP page's budget card.
     */
    public function storeAllocation(Request $request, Pap $pap)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeManage($user, $pap);

        $validated = $request->validateWithBag('allocation', [
            'fund_source_id' => ['required', 'exists:fund_sources,id'],
            'expense_class' => ['nullable', Rule::in(array_keys(BudgetAllocation::EXPENSE_CLASSES))],
            'object_code' => ['nullable', 'string', 'max:50'],
            'particulars' => ['required', 'string', 'max:255'],
            'allocated_amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ], [
            'allocated_amount.min' => 'Enter an allotment greater than ₱0.00.',
            'particulars.required' => 'Describe the budget line, e.g. "Training expenses".',
        ]);

        $line = DB::transaction(function () use ($pap, $validated, $user) {
            $line = $pap->budgetAllocations()->create($validated + [
                'fiscal_year_id' => $pap->fiscal_year_id,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            BudgetAuditLog::record($line, BudgetAuditLog::CREATED, $this->readableFunds($this->snapshot($line, self::LINE_FIELDS, 'new')), $user);

            return $line;
        });

        return redirect()
            ->to(route('paps.show', $pap).'#budget')
            ->with('budget_success', 'Budget line added: '.$line->label().', allotment '.ReportService::peso($line->allocated_amount).'.');
    }

    /**
     * POST /paps/{pap}/budget-transactions (paps.budget-transactions.store,
     * can:paps.update + PapScope::canManage). Records an obligation (ORS/BURS)
     * or disbursement (DV/check) against one of the PAP's budget lines,
     * refreshes the line's totals and logs the entry in budget_audit_logs.
     * An obligation may not exceed the unobligated balance; a disbursement
     * may not exceed the unpaid obligations. Errors use the "transaction" bag.
     */
    public function storeTransaction(Request $request, Pap $pap)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeManage($user, $pap);

        $validated = $request->validateWithBag('transaction', [
            'budget_allocation_id' => [
                'required',
                Rule::exists('budget_allocations', 'id')->where('pap_id', $pap->id),
            ],
            'type' => ['required', Rule::in(BudgetTransaction::TYPES)],
            'transaction_date' => ['required', 'date', 'before_or_equal:'.now('Asia/Manila')->toDateString()],
            'reference_no' => ['required', 'string', 'max:60'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'particulars' => ['nullable', 'string', 'max:255'],
        ], [
            'budget_allocation_id.exists' => 'Choose a budget line of this PAP.',
            'reference_no.required' => 'Enter the ORS/BURS number for an obligation, or the DV/check number for a disbursement.',
            'transaction_date.before_or_equal' => 'The date cannot be in the future.',
        ]);

        $transaction = DB::transaction(function () use ($validated, $pap, $user) {
            // Lock the line and recompute its totals from the ledger so two
            // clerks recording at once cannot both pass the balance check.
            /** @var BudgetAllocation $line */
            $line = BudgetAllocation::whereKey($validated['budget_allocation_id'])->lockForUpdate()->firstOrFail();
            $line->recalculateTotals();

            $amount = round((float) $validated['amount'], 2);

            // 0.004 tolerates float rounding below one centavo.
            if ($validated['type'] === BudgetTransaction::OBLIGATION && $amount > $line->unobligatedBalance() + 0.004) {
                throw ValidationException::withMessages([
                    'amount' => 'An obligation of '.ReportService::peso($amount).' is more than the unobligated balance of '
                        .ReportService::peso($line->unobligatedBalance()).' on this line.',
                ])->errorBag('transaction');
            }

            if ($validated['type'] === BudgetTransaction::DISBURSEMENT && $amount > $line->unpaidObligations() + 0.004) {
                throw ValidationException::withMessages([
                    'amount' => 'A disbursement of '.ReportService::peso($amount).' is more than the unpaid obligations of '
                        .ReportService::peso($line->unpaidObligations()).' on this line. Record the obligation first.',
                ])->errorBag('transaction');
            }

            $transaction = $line->transactions()->create([
                'pap_id' => $pap->id,
                'type' => $validated['type'],
                'transaction_date' => $validated['transaction_date'],
                'reference_no' => $validated['reference_no'],
                'amount' => $amount,
                'particulars' => $validated['particulars'] ?? null,
                'created_by' => $user->id,
            ]);

            $line->recalculateTotals();

            BudgetAuditLog::record($transaction, BudgetAuditLog::CREATED, $this->snapshot($transaction, self::ENTRY_FIELDS, 'new'), $user);

            return $transaction;
        });

        return redirect()
            ->to(route('paps.show', $pap).'#budget')
            ->with('budget_success', $transaction->type.' '.$transaction->reference_no.' recorded: '.ReportService::peso($transaction->amount).'.');
    }

    /**
     * Edit a budget line. The allotment cannot drop below what is already
     * obligated on the line (obligations <= allotment always holds).
     *
     * PUT /paps/{pap}/budget-allocations/{allocation}
     * (paps.budget-allocations.update, can:paps.update + PapScope::canManage;
     * 404 when the line is not this PAP's). Only changed fields are saved and
     * logged in budget_audit_logs. Errors use the per-line bag "line{id}" so
     * the right row reopens.
     */
    public function updateAllocation(Request $request, Pap $pap, BudgetAllocation $allocation)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeManage($user, $pap);
        $this->assertLineOfPap($pap, $allocation);

        $bag = 'line'.$allocation->id;
        $back = route('paps.show', $pap).'#line-'.$allocation->id;

        $validated = $request->validateWithBag($bag, [
            'fund_source_id' => ['required', 'exists:fund_sources,id'],
            'expense_class' => ['nullable', Rule::in(array_keys(BudgetAllocation::EXPENSE_CLASSES))],
            'object_code' => ['nullable', 'string', 'max:50'],
            'particulars' => ['required', 'string', 'max:255'],
            'allocated_amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ], [
            'allocated_amount.min' => 'Enter an allotment greater than ₱0.00.',
            'particulars.required' => 'Describe the budget line, e.g. "Training expenses".',
        ]);

        $changes = DB::transaction(function () use ($allocation, $validated, $user, $bag, $back) {
            /** @var BudgetAllocation $line */
            $line = BudgetAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            $line->recalculateTotals();

            $allotment = round((float) $validated['allocated_amount'], 2);

            if ($allotment + 0.004 < $line->obligations()) {
                throw ValidationException::withMessages([
                    'allocated_amount' => 'The allotment cannot be less than the '.ReportService::peso($line->obligations())
                        .' already obligated on this line. Correct or delete the obligations first.',
                ])->errorBag($bag)->redirectTo($back);
            }

            $validated['allocated_amount'] = $allotment;
            $before = $line->only(self::LINE_FIELDS);
            $changes = BudgetAuditLog::diff($before, array_intersect_key($validated, array_flip(self::LINE_FIELDS)));

            if ($changes === []) {
                return [];
            }

            $line->fill($validated);
            $line->updated_by = $user->id;
            $line->save();

            BudgetAuditLog::record($line, BudgetAuditLog::UPDATED, $this->readableFunds($changes), $user);

            return $changes;
        });

        // Notices render inside the budget card; validation errors reopen the row at $back.
        return redirect()
            ->to(route('paps.show', $pap).'#budget')
            ->with('budget_success', $changes === []
                ? 'Nothing was changed on '.$allocation->label().'.'
                : 'Budget line updated: '.$allocation->fresh()->label().'. The change is in the budget change log.');
    }

    /**
     * Delete a budget line. Refused while any obligation or disbursement is recorded on it.
     *
     * DELETE /paps/{pap}/budget-allocations/{allocation}
     * (paps.budget-allocations.destroy, can:paps.update + PapScope::canManage;
     * 404 when the line is not this PAP's). The deletion is logged in
     * budget_audit_logs with the line's last values.
     */
    public function destroyAllocation(Pap $pap, BudgetAllocation $allocation)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeManage($user, $pap);
        $this->assertLineOfPap($pap, $allocation);

        $label = $allocation->label();
        $blocker = null;

        DB::transaction(function () use ($allocation, $user, &$blocker) {
            // Locked so an entry cannot be recorded on the line between the
            // count below and the delete.
            /** @var BudgetAllocation $line */
            $line = BudgetAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();

            $entries = $line->transactions()->count();

            if ($entries > 0) {
                $blocker = $line->label()." can't be deleted: {$entries} obligation/disbursement "
                    .str('entry')->plural($entries).' are recorded against it. Delete or correct those entries first; the ledger must stay complete.';

                return;
            }

            BudgetAuditLog::record($line, BudgetAuditLog::DELETED, $this->readableFunds($this->snapshot($line, self::LINE_FIELDS, 'old')), $user);

            $line->delete();
        });

        if ($blocker) {
            return redirect()->to(route('paps.show', $pap).'#budget')->with('budget_error', $blocker);
        }

        return redirect()
            ->to(route('paps.show', $pap).'#budget')
            ->with('budget_success', "Budget line deleted: {$label}. The deletion is in the budget change log.");
    }

    /**
     * Edit an obligation or disbursement. Type and budget line are fixed
     * (delete and record again to change them). Checks, per budget line,
     * because entries are not linked to a specific ORS:
     *   - obligations after the edit <= allotment
     *   - obligations after the edit >= disbursements already made
     *   - disbursements after the edit <= obligations
     *
     * PUT /paps/{pap}/budget-transactions/{transaction}
     * (paps.budget-transactions.update, can:paps.update + PapScope::canManage;
     * 404 when the entry's line is not this PAP's). Line and entry are
     * locked while checking; only changed fields are saved and logged in
     * budget_audit_logs. Errors use the per-entry bag "entry{id}".
     */
    public function updateTransaction(Request $request, Pap $pap, BudgetTransaction $transaction)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeManage($user, $pap);
        $this->assertEntryOfPap($pap, $transaction);

        $bag = 'entry'.$transaction->id;
        $back = route('paps.show', $pap).'#entry-'.$transaction->id;

        $validated = $request->validateWithBag($bag, [
            'transaction_date' => ['required', 'date', 'before_or_equal:'.now('Asia/Manila')->toDateString()],
            'reference_no' => ['required', 'string', 'max:60'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'particulars' => ['nullable', 'string', 'max:255'],
        ], [
            'reference_no.required' => 'Enter the ORS/BURS number for an obligation, or the DV/check number for a disbursement.',
            'transaction_date.before_or_equal' => 'The date cannot be in the future.',
            'amount.min' => 'Enter an amount greater than ₱0.00.',
        ]);

        $changes = DB::transaction(function () use ($transaction, $validated, $user, $bag, $back) {
            /** @var BudgetAllocation $line */
            $line = BudgetAllocation::whereKey($transaction->budget_allocation_id)->lockForUpdate()->firstOrFail();
            $line->recalculateTotals();

            /** @var BudgetTransaction $entry */
            $entry = BudgetTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            $amount = round((float) $validated['amount'], 2);
            $delta = $amount - (float) $entry->amount;

            if ($message = $this->ledgerViolation($line, $entry->type, $delta, (float) $entry->amount)) {
                throw ValidationException::withMessages(['amount' => $message])->errorBag($bag)->redirectTo($back);
            }

            $validated['amount'] = $amount;
            // Normalise to Y-m-d so the diff below does not report a change
            // when only the date's input format differs.
            $validated['transaction_date'] = Carbon::parse($validated['transaction_date'])->toDateString();
            $changes = BudgetAuditLog::diff($entry->only(self::ENTRY_FIELDS), array_intersect_key($validated, array_flip(self::ENTRY_FIELDS)));

            if ($changes === []) {
                return [];
            }

            $entry->fill($validated)->save();
            $line->recalculateTotals();

            BudgetAuditLog::record($entry, BudgetAuditLog::UPDATED, $changes, $user);

            return $changes;
        });

        // Notices render inside the budget card; validation errors reopen the row at $back.
        return redirect()
            ->to(route('paps.show', $pap).'#budget')
            ->with('budget_success', $changes === []
                ? 'Nothing was changed on '.$transaction->type.' '.$transaction->reference_no.'.'
                : $transaction->type.' '.($validated['reference_no']).' updated. The change is in the budget change log.');
    }

    /**
     * Delete an obligation or disbursement. An obligation cannot be deleted
     * when the line's disbursements would then exceed its obligations.
     *
     * DELETE /paps/{pap}/budget-transactions/{transaction}
     * (paps.budget-transactions.destroy, can:paps.update + PapScope::canManage;
     * 404 when the entry's line is not this PAP's). Logs the entry's last
     * values in budget_audit_logs, deletes it and refreshes the line totals.
     */
    public function destroyTransaction(Pap $pap, BudgetTransaction $transaction)
    {
        /** @var User $user */
        $user = Auth::user();

        $this->authorizeManage($user, $pap);
        $this->assertEntryOfPap($pap, $transaction);

        $label = $transaction->type.' '.$transaction->reference_no;
        $blocker = null;

        DB::transaction(function () use ($transaction, $user, &$blocker) {
            /** @var BudgetAllocation $line */
            $line = BudgetAllocation::whereKey($transaction->budget_allocation_id)->lockForUpdate()->firstOrFail();
            $line->recalculateTotals();

            /** @var BudgetTransaction $entry */
            $entry = BudgetTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if ($blocker = $this->ledgerViolation($line, $entry->type, -1 * (float) $entry->amount, (float) $entry->amount, deleting: true)) {
                return;
            }

            BudgetAuditLog::record($entry, BudgetAuditLog::DELETED, $this->snapshot($entry, self::ENTRY_FIELDS, 'old'), $user);

            $entry->delete();
            $line->recalculateTotals();
        });

        if ($blocker) {
            return redirect()->to(route('paps.show', $pap).'#budget')->with('budget_error', $blocker);
        }

        return redirect()
            ->to(route('paps.show', $pap).'#budget')
            ->with('budget_success', "{$label} deleted (".ReportService::peso($transaction->amount).'). The deletion is in the budget change log.');
    }

    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    /** Budget line fields tracked in the audit log. */
    private const LINE_FIELDS = ['fund_source_id', 'expense_class', 'object_code', 'particulars', 'allocated_amount', 'remarks'];

    /** Ledger entry fields tracked in the audit log. */
    private const ENTRY_FIELDS = ['type', 'transaction_date', 'reference_no', 'amount', 'particulars'];

    /**
     * 404 unless the budget line belongs to the PAP in the URL, so a user who
     * may manage one PAP cannot edit another PAP's line by changing the id.
     */
    private function assertLineOfPap(Pap $pap, BudgetAllocation $line): void
    {
        abort_unless((int) $line->pap_id === (int) $pap->id, 404);
    }

    /**
     * 404 unless the ledger entry's budget line belongs to the PAP in the URL
     * (checked through the line, which is what carries the PAP).
     */
    private function assertEntryOfPap(Pap $pap, BudgetTransaction $entry): void
    {
        $linePapId = BudgetAllocation::whereKey($entry->budget_allocation_id)->value('pap_id');

        abort_unless((int) $linePapId === (int) $pap->id, 404);
    }

    /**
     * Why changing an entry by $delta would break the line's ledger, or
     * null when it is fine. Rules, per budget line:
     *   obligations <= allotment, disbursements <= obligations.
     * Only an increase is checked against the ceiling, so an already
     * inconsistent legacy line can still be corrected downwards.
     *
     * @param  BudgetAllocation  $line  locked line with freshly recalculated totals
     * @param  float  $delta  change to the entry's amount (negative when lowering or deleting)
     * @param  float  $current  the entry's amount before the change, used to state the largest allowed amount
     * @param  bool  $deleting  true to word the message for a deletion
     */
    private function ledgerViolation(BudgetAllocation $line, string $type, float $delta, float $current = 0, bool $deleting = false): ?string
    {
        $peso = fn ($v) => ReportService::peso($v);
        $allotment = $line->allotment();
        $obligations = $line->obligations();
        $disbursements = $line->disbursements();

        if ($type === BudgetTransaction::OBLIGATION) {
            $after = round($obligations + $delta, 2);

            if ($delta > 0 && $after > $allotment + 0.004) {
                return 'This would bring obligations on the line to '.$peso($after).', more than its '.$peso($allotment)
                    .' allotment. The most this obligation can be is '.$peso(max(0, $allotment - $obligations + $current)).'.';
            }

            if ($after + 0.004 < $disbursements) {
                return $deleting
                    ? 'This obligation can\'t be deleted: '.$peso($disbursements).' has already been disbursed on this line, and only '
                        .$peso($after).' of obligations would remain. Delete or correct the disbursement first.'
                    : 'Obligations on this line would drop to '.$peso($after).', below the '.$peso($disbursements)
                        .' already disbursed. Correct the disbursement first.';
            }
        }

        if ($type === BudgetTransaction::DISBURSEMENT) {
            $after = round($disbursements + $delta, 2);

            if ($delta > 0 && $after > $obligations + 0.004) {
                return 'This would bring disbursements on the line to '.$peso($after).', more than the '.$peso($obligations)
                    .' obligated. The most this disbursement can be is '.$peso(max(0, $obligations - $disbursements + $current))
                    .'. Record or correct the obligation first.';
            }
        }

        return null;
    }

    /**
     * Field values of a record as audit "changes": side 'new' for a
     * created record, 'old' for a deleted one. Empty fields are left out.
     *
     * @param  array<int, string>  $fields
     * @param  'new'|'old'  $side
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function snapshot(Model $record, array $fields, string $side): array
    {
        $changes = [];

        foreach ($fields as $field) {
            $value = BudgetAuditLog::normalise($field, $record->getAttribute($field));

            if ($value === null) {
                continue;
            }

            $changes[$field] = $side === 'new' ? ['old' => null, 'new' => $value] : ['old' => $value, 'new' => null];
        }

        return $changes;
    }

    /**
     * Store fund source names, not ids, so the log reads the same after a rename or delete.
     * Uses the fund code when there is one, else the name; an id that no
     * longer exists is kept as is.
     *
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function readableFunds(array $changes): array
    {
        if (! isset($changes['fund_source_id'])) {
            return $changes;
        }

        $names = FundSource::whereIn('id', array_filter([$changes['fund_source_id']['old'], $changes['fund_source_id']['new']]))
            ->get()
            ->mapWithKeys(fn ($f) => [(string) $f->id => $f->code ?: $f->name]);

        $changes['fund_source_id'] = [
            'old' => $changes['fund_source_id']['old'] !== null ? ($names[(string) $changes['fund_source_id']['old']] ?? $changes['fund_source_id']['old']) : null,
            'new' => $changes['fund_source_id']['new'] !== null ? ($names[(string) $changes['fund_source_id']['new']] ?? $changes['fund_source_id']['new']) : null,
        ];

        return $changes;
    }

    /**
     * 403 unless the user may manage this PAP organisationally
     * (PapScope::canManage). The permission itself is checked by the route.
     */
    private function authorizeManage(User $user, Pap $pap): void
    {
        abort_unless(
            $this->scope->canManage($user, $pap),
            403,
            'You can only change PAPs of your own division (Sector Heads: your sector).'
        );
    }

    /** Why the PAP cannot be deleted, or null when it can. */
    private function deleteBlocker(Pap $pap): ?string
    {
        $taskCount = $pap->tasks()->count();

        if ($taskCount > 0) {
            $activityTaskCount = $pap->tasks()->whereNotNull('pap_activity_id')->count();
            $activityCount = $pap->activities()->whereHas('tasks')->count();

            return "{$pap->pap_code} cannot be deleted: it has {$taskCount} ".str('task')->plural($taskCount)
                .($activityTaskCount > 0 ? " ({$activityTaskCount} under {$activityCount} ".str('activity')->plural($activityCount).')' : '')
                .'. Deleting it would hide their review history. Cancel or complete the work and set the PAP status to Cancelled or Completed instead.';
        }

        $transactionCount = $pap->budgetTransactions()->count();

        if ($transactionCount > 0) {
            return "{$pap->pap_code} cannot be deleted: {$transactionCount} obligation/disbursement "
                .str('entry')->plural($transactionCount).' are recorded against it. Financial records must stay on file; set the PAP status to Cancelled instead.';
        }

        return null;
    }

    /**
     * Same definition as the PAP Accomplishment report: completed
     * activities / activities planned (Cancelled excluded). Task completion
     * is reported alongside on the same basis. Uses loaded relations.
     *
     * @return array{activities: int, completed: int, pct: ?float, tasks: int, tasks_completed: int, task_pct: ?float}
     */
    private function physicalProgress(Pap $pap): array
    {
        $activities = $pap->activities->reject(fn (PapActivity $a) => $a->status === 'Cancelled');
        $completed = $activities->filter(fn (PapActivity $a) => $a->monitoringStatus() === 'Completed')->count();

        $tasks = $pap->tasks->reject(fn ($t) => $t->status?->name === 'Cancelled');
        $tasksDone = $tasks->filter(fn ($t) => $t->status?->name === 'Completed')->count();

        return [
            'activities' => $activities->count(),
            'completed' => $completed,
            'pct' => $activities->count() ? round($completed / $activities->count() * 100, 1) : null,
            'tasks' => $tasks->count(),
            'tasks_completed' => $tasksDone,
            'task_pct' => $tasks->count() ? round($tasksDone / $tasks->count() * 100, 1) : null,
        ];
    }

    /**
     * Budget totals across the PAP's budget lines, from the stored line
     * totals: utilization is obligations / allotment, disbursement rate is
     * disbursements / obligations (null when the base is zero).
     *
     * @return array{lines: int, allotment: float, obligations: float, disbursements: float, unobligated: float, utilization_pct: ?float, disbursement_pct: ?float}
     */
    private function financialProgress(Pap $pap): array
    {
        $lines = $pap->budgetAllocations;
        $allotment = round((float) $lines->sum(fn ($l) => (float) $l->allocated_amount), 2);
        $obligations = round((float) $lines->sum(fn ($l) => (float) $l->obligated_amount), 2);
        $disbursements = round((float) $lines->sum(fn ($l) => (float) $l->expended_amount), 2);

        return [
            'lines' => $lines->count(),
            'allotment' => $allotment,
            'obligations' => $obligations,
            'disbursements' => $disbursements,
            'unobligated' => round($allotment - $obligations, 2),
            'utilization_pct' => $allotment > 0 ? round($obligations / $allotment * 100, 1) : null,
            'disbursement_pct' => $obligations > 0 ? round($disbursements / $obligations * 100, 1) : null,
        ];
    }

    /**
     * Validation shared by store and update. The division must be one the
     * user may manage, and the output category must belong to the chosen
     * program. pap_code is only returned for users who may set it.
     *
     * @param  Pap|null  $pap  the PAP being edited; null when creating
     * @return array<string, mixed> validated PAP attributes
     */
    private function validatePap(Request $request, User $user, ?Pap $pap = null): array
    {
        $divisionIds = $this->manageableDivisionIds($user);

        // PAP code: generated on save (store). Administrators may type one:
        // on create after ticking "Override automatic code", on edit always.
        // For everyone else the field is not validated, so not saved.
        $codeRules = [];

        if ($this->canSetPapCode($user)) {
            $codeRules = [
                'override_pap_code' => ['nullable', 'boolean'],
                'pap_code' => array_values(array_filter([
                    // Create: only read when the override box is ticked.
                    $pap ? null : 'exclude_unless:override_pap_code,1',
                    'required', 'string', 'max:100',
                    Rule::unique('paps', 'pap_code')->ignore($pap?->id),
                ])),
            ];
        }

        $validated = $request->validate($codeRules + [
            'fiscal_year_id' => 'required|exists:fiscal_years,id',
            'division_id' => ['required', Rule::in($divisionIds)],
            'fund_source_id' => 'required|exists:fund_sources,id',
            'program_id' => 'required|exists:programs,id',
            'output_category_id' => [
                'required',
                Rule::exists('output_categories', 'id')->where('program_id', $request->input('program_id')),
            ],
            'focal_user_id' => 'nullable|exists:users,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status_id' => 'required|exists:pap_statuses,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ], [
            'division_id.in' => 'Choose a division within your sector or division.',
            'output_category_id.exists' => 'Choose an output category that belongs to the selected program.',
            'pap_code.required' => $pap
                ? 'Enter the PAP code.'
                : 'Enter the PAP code, or untick "Override automatic code" to let BROMS assign one.',
            'pap_code.unique' => 'Another PAP already uses this code. Enter a different one.',
        ]);

        unset($validated['override_pap_code']);

        if (isset($validated['pap_code'])) {
            $validated['pap_code'] = trim($validated['pap_code']);
        }

        return $validated;
    }

    /**
     * Who may type a PAP code instead of the automatic one (create) or
     * change it (edit): System / Super Administrators and system.manage.
     */
    private function canSetPapCode(User $user): bool
    {
        return $user->isAdmin() || $user->can('system.manage');
    }

    /**
     * Divisions the user may file or move a PAP into: every division in
     * scope for administrators and Sector Heads, otherwise only the user's
     * own division (none when the user has no division).
     *
     * @return array<int>
     */
    private function manageableDivisionIds(User $user): array
    {
        return match ($this->scope->level($user)) {
            'all', 'sector' => $this->scope->divisions($user)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            default => $user->division_id ? [(int) $user->division_id] : [],
        };
    }

    /**
     * Dropdown options for the PAP list filters and the create / edit form
     * (all fiscal years and users; active statuses, fund sources, programs
     * and output categories; active divisions limited by scope).
     *
     * @return array<string, mixed>
     */
    private function formOptions(User $user): array
    {
        $manageable = $this->manageableDivisionIds($user);

        return [
            'fiscalYears' => FiscalYear::orderByDesc('year')->get(),
            // Filter list: what the user can see; form list: what they can manage.
            'divisions' => $this->scope->divisions($user)->where('is_active', true)->values(),
            'formDivisions' => $this->scope->divisions($user)
                ->filter(fn ($d) => in_array((int) $d->id, $manageable, true) && $d->is_active)
                ->values(),
            'statuses' => PapStatus::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(),
            'fundSources' => FundSource::where('is_active', true)->orderBy('name')->get(),
            'programs' => Program::where('is_active', true)->orderBy('name')->get(),
            'outputCategories' => OutputCategory::where('is_active', true)->orderBy('name')->get(),
            'users' => User::orderBy('name')->get(['id', 'name']),
            'canSetPapCode' => $this->canSetPapCode($user),
        ];
    }
}
