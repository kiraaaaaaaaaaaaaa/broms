<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\User;
use App\Notifications\DocumentReturned;
use App\Notifications\DocumentRouted;
use App\Services\Impersonation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Routing actions on a document: Route (forward), Mark received, Mark
 * acted, Release, File, Return.
 *
 * Authorization: DocumentPolicy::act (member or head of the current
 * holder; admins). Legality: Document::TRANSITIONS for the current
 * status; an illegal action returns 422 (JSON, or the detail page with
 * the reason). Each action locks the document row, so a double-click or
 * two people acting at once cannot both apply.
 *
 * Route and Return notify the people at the receiving end
 * (DocumentRouted / DocumentReturned, database channel, queued) after the
 * change is committed; a notification failure never undoes the action.
 */
class DocumentRoutingController extends Controller
{
    /** Button labels per action, used in the "not allowed" message. */
    private const LABELS = [
        'route' => 'Route',
        'receive' => 'Mark received',
        'act' => 'Mark acted',
        'release' => 'Release',
        'file' => 'File',
        'return' => 'Return',
    ];

    /**
     * Forward the document to a sector, division, section or person. Closes
     * the current hop as Released when it was received or acted on, opens a
     * new Routed hop, moves the holder columns to the target and notifies
     * the people there (DocumentRouted).
     *
     * Route: POST /documents/{document}/routing/route
     * (documents.routing.route). Target must be active and differ from the
     * current holder. Redirects to the detail page (#routing).
     */
    public function route(Request $request, Document $document)
    {
        Gate::authorize('act', $document);

        $validated = $request->validate([
            'target' => ['required', 'string', 'regex:/^(office|division|unit|user):\d+$/'],
            'action_requested' => ['required', Rule::in(DocumentRouting::ACTIONS_REQUESTED)],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ], [
            'target.required' => 'Choose where to route the document.',
            'target.regex' => 'Choose where to route the document.',
        ]);

        [$type, $id] = explode(':', $validated['target']);
        // Null when the unit or person does not exist or is inactive.
        $target = Document::resolveTarget($type, (int) $id);

        if (! $target) {
            throw ValidationException::withMessages(['target' => 'That unit or person is not active.']);
        }

        if ($target == $document->holderTarget()) {
            throw ValidationException::withMessages(['target' => 'The document is already with that unit. Choose a different destination.']);
        }

        return $this->transition($request, $document, 'route', function (Document $doc, ?DocumentRouting $hop, User $user) use ($target, $validated) {
            $now = now();
            $from = $doc->holderTarget();

            // Only a hop the holder has taken in (Received / Acted) is closed
            // as Released; any other hop status is left as recorded.
            if ($hop && in_array($hop->status, [DocumentRouting::STATUS_RECEIVED, DocumentRouting::STATUS_ACTED], true)) {
                $hop->update([
                    'status' => DocumentRouting::STATUS_RELEASED,
                    'released_by' => $user->id,
                    'released_acting_by' => Impersonation::actorId(),
                    'released_at' => $now,
                ]);
            }

            DocumentRouting::create([
                'document_id' => $doc->id,
                'sequence' => ($hop?->sequence ?? 0) + 1,
                'from_type' => $from['type'],
                'from_office_id' => $from['office_id'],
                'from_division_id' => $from['division_id'],
                'from_unit_id' => $from['unit_id'],
                'from_user_id' => $from['user_id'],
                'to_type' => $target['type'],
                'to_office_id' => $target['office_id'],
                'to_division_id' => $target['division_id'],
                'to_unit_id' => $target['unit_id'],
                'to_user_id' => $target['user_id'],
                'action_requested' => $validated['action_requested'],
                'remarks' => $validated['remarks'] ?? null,
                'routed_by' => $user->id,
                'routed_acting_by' => Impersonation::actorId(),
                'routed_at' => $now,
                'status' => DocumentRouting::STATUS_ROUTED,
            ]);

            $doc->update(Document::holderColumns($target) + [
                'tracking_status' => Document::STATUS_ROUTED,
                'status_changed_at' => $now,
            ]);

            return true;
        }, 'Routed. The receiving unit must mark it received.', function (Document $doc, DocumentRouting $hop, User $user) use ($validated) {
            return new DocumentRouted(
                $doc,
                $hop->to_type,
                $hop->toLabel(),
                $hop->from_type ? $hop->fromLabel() : null,
                $user->name,
                $validated['action_requested'],
                $validated['remarks'] ?? null,
            );
        });
    }

    /**
     * The current holder confirms the routed document arrived: the latest
     * hop becomes Received and the document's status Received.
     *
     * Route: POST /documents/{document}/routing/receive
     * (documents.routing.receive). Redirects to the detail page (#routing).
     */
    public function receive(Request $request, Document $document)
    {
        Gate::authorize('act', $document);

        return $this->transition($request, $document, 'receive', function (Document $doc, ?DocumentRouting $hop, User $user) {
            if (! $hop || $hop->status !== DocumentRouting::STATUS_ROUTED) {
                return 'There is no routed hop waiting to be received.';
            }

            $now = now();

            $hop->update([
                'status' => DocumentRouting::STATUS_RECEIVED,
                'received_by' => $user->id,
                'received_acting_by' => Impersonation::actorId(),
                'received_at' => $now,
            ]);

            $doc->update([
                'tracking_status' => Document::STATUS_RECEIVED,
                'status_changed_at' => $now,
            ]);

            return true;
        }, 'Marked received.');
    }

    /**
     * Record that the holder acted on the received document, with an
     * optional note of the action taken. Hop and document become Acted.
     *
     * Route: POST /documents/{document}/routing/act (documents.routing.act).
     * Redirects to the detail page (#routing).
     */
    public function act(Request $request, Document $document)
    {
        Gate::authorize('act', $document);

        $validated = $request->validate([
            'action_taken' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->transition($request, $document, 'act', function (Document $doc, ?DocumentRouting $hop, User $user) use ($validated) {
            if (! $hop || $hop->status !== DocumentRouting::STATUS_RECEIVED) {
                return 'The current hop has not been received yet.';
            }

            $now = now();

            $hop->update([
                'status' => DocumentRouting::STATUS_ACTED,
                'acted_by' => $user->id,
                'acted_acting_by' => Impersonation::actorId(),
                'acted_at' => $now,
                'action_taken' => $validated['action_taken'] ?? null,
            ]);

            $doc->update([
                'tracking_status' => Document::STATUS_ACTED,
                'status_changed_at' => $now,
            ]);

            return true;
        }, 'Marked acted.');
    }

    /**
     * Close the document as Released, with optional closing remarks. Sets
     * released_at; a Released document allows no further routing actions
     * and can no longer be edited or deleted.
     *
     * Route: POST /documents/{document}/routing/release
     * (documents.routing.release). Redirects to the detail page (#routing).
     */
    public function release(Request $request, Document $document)
    {
        Gate::authorize('act', $document);

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->transition($request, $document, 'release', function (Document $doc, ?DocumentRouting $hop, User $user) use ($validated) {
            $now = now();

            $hop?->update([
                'status' => DocumentRouting::STATUS_RELEASED,
                'released_by' => $user->id,
                'released_acting_by' => Impersonation::actorId(),
                'released_at' => $now,
                'closing_remarks' => $validated['remarks'] ?? null,
            ]);

            $doc->update([
                'tracking_status' => Document::STATUS_RELEASED,
                'status_changed_at' => $now,
                'released_at' => $now,
            ]);

            return true;
        }, 'Released. The document is closed.');
    }

    /**
     * Close the document as Filed with the current holder, with optional
     * closing remarks. Sets filed_at; like Release, this ends routing.
     *
     * Route: POST /documents/{document}/routing/file (documents.routing.file).
     * Redirects to the detail page (#routing).
     */
    public function file(Request $request, Document $document)
    {
        Gate::authorize('act', $document);

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->transition($request, $document, 'file', function (Document $doc, ?DocumentRouting $hop, User $user) use ($validated) {
            $now = now();

            $hop?->update([
                'status' => DocumentRouting::STATUS_FILED,
                'closing_remarks' => $validated['remarks'] ?? null,
            ]);

            $doc->update([
                'tracking_status' => Document::STATUS_FILED,
                'status_changed_at' => $now,
                'filed_at' => $now,
            ]);

            return true;
        }, 'Filed. The document is closed.');
    }

    /**
     * Send the document back to the previous holder with a required reason.
     * The current hop is closed as Returned and a new Routed hop to the
     * previous holder is opened (it must be received again there). Notifies
     * the people at the previous holder (DocumentReturned).
     *
     * Route: POST /documents/{document}/routing/return
     * (documents.routing.return). Not possible at the first hop. Redirects
     * to the detail page (#routing).
     */
    public function return(Request $request, Document $document)
    {
        Gate::authorize('act', $document);

        $validated = $request->validate([
            'remarks' => ['required', 'string', 'max:1000'],
        ], [
            'remarks.required' => 'Give the reason for returning the document.',
        ]);

        return $this->transition($request, $document, 'return', function (Document $doc, ?DocumentRouting $hop, User $user) use ($validated) {
            if (! $hop || ! $hop->from_type) {
                return 'This is where the document was logged in; there is no earlier holder to return it to.';
            }

            $now = now();
            $back = $hop->fromTarget();
            $here = $doc->holderTarget();

            $hop->update([
                'status' => DocumentRouting::STATUS_RETURNED,
                'closing_remarks' => $validated['remarks'],
                'released_by' => $user->id,
                'released_acting_by' => Impersonation::actorId(),
                'released_at' => $now,
            ]);

            DocumentRouting::create([
                'document_id' => $doc->id,
                'sequence' => $hop->sequence + 1,
                'from_type' => $here['type'],
                'from_office_id' => $here['office_id'],
                'from_division_id' => $here['division_id'],
                'from_unit_id' => $here['unit_id'],
                'from_user_id' => $here['user_id'],
                'to_type' => $back['type'],
                'to_office_id' => $back['office_id'],
                'to_division_id' => $back['division_id'],
                'to_unit_id' => $back['unit_id'],
                'to_user_id' => $back['user_id'],
                'action_requested' => 'For action',
                'remarks' => 'Returned: '.$validated['remarks'],
                'routed_by' => $user->id,
                'routed_acting_by' => Impersonation::actorId(),
                'routed_at' => $now,
                'status' => DocumentRouting::STATUS_ROUTED,
            ]);

            $doc->update(Document::holderColumns($back) + [
                'tracking_status' => Document::STATUS_RETURNED,
                'status_changed_at' => $now,
            ]);

            return true;
        }, 'Returned to the previous holder.', function (Document $doc, DocumentRouting $hop, User $user) use ($validated) {
            return new DocumentReturned(
                $doc,
                $hop->to_type,
                $hop->toLabel(),
                $hop->from_type ? $hop->fromLabel() : null,
                $user->name,
                $validated['remarks'],
            );
        });
    }

    /**
     * Run one action under a row lock. $apply returns true when applied,
     * or a string reason when the hop is not in a state that allows it.
     * $notification (optional) builds the notification for the people at
     * the new hop's destination; it runs only after the commit.
     *
     * Legality is re-checked against the locked row (Document::allows), so
     * a stale page cannot apply an action the status no longer permits.
     *
     * @param  callable(Document, ?DocumentRouting, User): (true|string)  $apply
     * @param  (callable(Document, DocumentRouting, User): \Illuminate\Notifications\Notification)|null  $notification
     */
    private function transition(Request $request, Document $document, string $action, callable $apply, string $success, ?callable $notification = null)
    {
        $user = $request->user();

        $result = DB::transaction(function () use ($document, $action, $apply, $user) {
            $doc = Document::whereKey($document->id)->lockForUpdate()->firstOrFail();

            if (! $doc->allows($action)) {
                return sprintf(
                    '"%s" is not allowed while the document is %s.',
                    self::LABELS[$action],
                    $doc->status()
                );
            }

            $hop = $this->currentHop($doc);

            return $apply($doc, $hop, $user);
        }, 3);

        if ($result !== true) {
            return $this->illegal($request, $document, (string) $result);
        }

        if ($notification) {
            $this->notifyArrival($document, $user, $notification);
        }

        return redirect()
            ->to(route('documents.show', $document).'#routing')
            ->with('success', $success);
    }

    /**
     * Latest hop. Documents registered before routing existed have none;
     * write hop 1 ("logged in" at the owner unit) so every action has one.
     * Returns null only when the document has no holder at all.
     */
    private function currentHop(Document $doc): ?DocumentRouting
    {
        $hop = DocumentRouting::where('document_id', $doc->id)->orderByDesc('sequence')->first();

        if ($hop) {
            return $hop;
        }

        $owner = $doc->holderTarget();

        if (! $owner['type']) {
            return null;
        }

        return DocumentRouting::create([
            'document_id' => $doc->id,
            'sequence' => 1,
            'to_type' => $owner['type'],
            'to_office_id' => $owner['office_id'],
            'to_division_id' => $owner['division_id'],
            'to_unit_id' => $owner['unit_id'],
            'to_user_id' => $owner['user_id'],
            'action_requested' => 'For action',
            'routed_by' => $doc->uploaded_by,
            'routed_at' => $doc->created_at ?? now(),
            'received_by' => $doc->uploaded_by,
            'received_at' => $doc->created_at ?? now(),
            'status' => $doc->status() === Document::STATUS_ACTED ? DocumentRouting::STATUS_ACTED : DocumentRouting::STATUS_RECEIVED,
        ]);
    }

    /**
     * Tell the people at the latest hop's destination that the document is
     * on its way to them. Runs after the commit; a failure is reported, not
     * thrown, because the routing itself already succeeded.
     */
    private function notifyArrival(Document $document, User $actor, callable $make): void
    {
        try {
            $doc = $document->fresh();

            $hop = $doc
                ? DocumentRouting::with(['toOffice', 'toDivision', 'toUnit', 'toUser', 'fromOffice', 'fromDivision', 'fromUnit', 'fromUser'])
                    ->where('document_id', $doc->id)
                    ->orderByDesc('sequence')
                    ->first()
                : null;

            if (! $hop) {
                return;
            }

            $recipients = $doc->notifyRecipients($hop->toTarget(), $actor);

            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, $make($doc, $hop, $actor));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Response for an action the document's state does not allow: 422 JSON
     * for API/fetch callers, otherwise the detail page re-rendered with the
     * reason (status 422) instead of a redirect.
     */
    private function illegal(Request $request, Document $document, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 422);
        }

        $data = app(DocumentController::class)->detailData($document->fresh(), $request->user(), [
            'transitionError' => $message,
        ]);

        return response()->view('documents.show', $data, 422);
    }
}
