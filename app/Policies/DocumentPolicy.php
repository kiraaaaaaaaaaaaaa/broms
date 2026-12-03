<?php

namespace App\Policies;

use App\Models\Document;
use App\Models\User;

/**
 * Document tracking authorization. Super / System Administrators pass
 * every check through Gate::before (AppServiceProvider).
 *
 *  - view / preview / download / slip: documents.view permission AND the
 *    document is in Document::visibleTo($user) (hierarchy rules).
 *  - act (route, receive, act, release, file, return): can view AND is a
 *    member or head of the CURRENT holder (Document::coversTarget). While
 *    the document has not left its owner, the holder is the owning unit.
 *  - uploadVersion / link: can act, or holds documents.update and can view.
 *  - viewAccessLog: heads of the owning unit (Supervisor of the section,
 *    Division Head of the division, Sector Head of the sector).
 *  - update (edit details): members and heads of the owning unit with
 *    documents.create or documents.update.
 *  - delete (soft): heads of the owning unit who also hold documents.delete
 *    (RoleSeeder grants it to Sector Head, Division Head and Supervisor).
 *    Status/hop rules for both live in Document::editBlocker() and
 *    Document::deleteBlocker() so they also apply to administrators.
 */
class DocumentPolicy
{
    /** Open the document logbooks: documents.view. Rows are still filtered by Document::visibleTo(). */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('documents.view');
    }

    /**
     * Open one document (also used for preview, download and the routing
     * slip): documents.view and the document is in Document::visibleTo().
     */
    public function view(User $user, Document $document): bool
    {
        if (! $user->hasPermissionTo('documents.view')) {
            return false;
        }

        // Same scope as the logbook list (DocumentController@index), so
        // the hierarchy rules live in one place.
        return Document::query()->visibleTo($user)->whereKey($document->getKey())->exists();
    }

    /** Register a new document: documents.create. */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('documents.create');
    }

    /**
     * Route, receive, act on, release, file or return the document: can view
     * it and is a member or head of its current holder.
     */
    public function act(User $user, Document $document): bool
    {
        if (! $this->view($user, $document)) {
            return false;
        }

        return Document::coversTarget($user, $document->holderTarget());
    }

    /**
     * Upload a new file version: can view, and mayChangeVisible() (holds
     * documents.update, or covers the current holder while still open).
     */
    public function uploadVersion(User $user, Document $document): bool
    {
        return $this->mayChangeVisible($user, $document) && $this->view($user, $document);
    }

    /** Link the document to a PAP or task, or remove a link: same rule as uploadVersion. */
    public function link(User $user, Document $document): bool
    {
        return $this->uploadVersion($user, $document);
    }

    /**
     * link for a document the caller already loaded through
     * Document::visibleTo($user): the same rule without repeating the
     * visibility query once per row (PAP page, Linked documents tab).
     */
    public function linkVisible(User $user, Document $document): bool
    {
        return $user->hasPermissionTo('documents.view') && $this->mayChangeVisible($user, $document);
    }

    /**
     * uploadVersion / link once the document is known to be visible: holds
     * documents.update, or covers the current holder while the document is
     * still open.
     */
    private function mayChangeVisible(User $user, Document $document): bool
    {
        $canUpdate = $user->hasPermissionTo('documents.update');

        // Released or Filed: the holder alone may no longer change files or
        // links; only documents.update holders may.
        if ($document->isClosed() && ! $canUpdate) {
            return false;
        }

        return $canUpdate || Document::coversTarget($user, $document->holderTarget());
    }

    /**
     * Edit the details (subject, category, reference no., sender/recipient,
     * dates, remarks): members and heads of the OWNING unit who can register
     * or update documents. Status rules (not Released/Filed) are enforced by
     * Document::editBlocker() in the controller, so they also bind admins.
     */
    public function update(User $user, Document $document): bool
    {
        if (! $this->view($user, $document)) {
            return false;
        }

        if (! $user->hasPermissionTo('documents.update') && ! $user->hasPermissionTo('documents.create')) {
            return false;
        }

        return Document::coversTarget($user, $document->ownerTarget());
    }

    /**
     * Soft delete: heads of the owning unit who hold documents.delete (and
     * administrators through Gate::before). Taking the permission off a role
     * turns deletion off for that role without touching this policy. The
     * "still at its first hop" rule is Document::deleteBlocker(), checked in
     * the controller.
     */
    public function delete(User $user, Document $document): bool
    {
        return $user->hasPermissionTo('documents.delete')
            && $this->view($user, $document)
            && $this->isOwnerHead($user, $document);
    }

    /** See who viewed, printed or changed the document: heads of the owning unit only. */
    public function viewAccessLog(User $user, Document $document): bool
    {
        return $this->isOwnerHead($user, $document);
    }

    /** Supervisor of the owning section, Division Head of its division, Sector Head of its sector. */
    private function isOwnerHead(User $user, Document $document): bool
    {
        $roles = $user->roleNames();
        $owner = $document->ownerTarget();
        $same = fn ($a, $b) => $a !== null && $b !== null && (int) $a === (int) $b;

        if (in_array('Sector Head', $roles, true) && $same($owner['office_id'], $user->office_id)) {
            return true;
        }

        if (in_array('Division Head', $roles, true) && $same($owner['division_id'], $user->division_id)) {
            return true;
        }

        // A Supervisor without a section supervises at division level.
        if (in_array('Supervisor', $roles, true)) {
            return $user->organizational_unit_id
                ? $same($owner['unit_id'], $user->organizational_unit_id)
                : $same($owner['division_id'], $user->division_id);
        }

        return false;
    }
}
