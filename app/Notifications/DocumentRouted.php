<?php

namespace App\Notifications;

use App\Models\Document;
use App\Notifications\Concerns\RecordsActingAdmin;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A document was routed (forwarded) to a section, division, sector or
 * person. Sent by DocumentRoutingController@route, after the routing is
 * committed, to the people Document::notifyRecipients() picks for the
 * receiving unit (its members and heads, or the person).
 *
 * Stores ids and labels only; NotificationPresenter builds the link
 * (documents.show) and the title when the notification is shown.
 */
class DocumentRouted extends Notification implements ShouldQueue
{
    use Queueable, RecordsActingAdmin, SendsWebPush;

    // Snapshot of the document taken when the routing is recorded; the model
    // itself is not kept on the notification.
    public int $documentId;

    public string $controlNo;

    public string $subject;

    public ?string $classification;

    /**
     * Arguments come from the DocumentRouting hop just created.
     *
     * @param  ?string  $toType  hop to_type of the receiver ('user' for a person)
     * @param  string  $toLabel  name of the receiving person or unit
     * @param  ?string  $fromLabel  who routed it; null when the hop has no from_type
     * @param  string  $actionRequested  what the receiver is asked to do (DocumentRouting::ACTIONS_REQUESTED)
     * @param  ?string  $remarks  optional note from the sender
     */
    public function __construct(
        Document $document,
        public ?string $toType,
        public string $toLabel,
        public ?string $fromLabel,
        public string $senderName,
        public string $actionRequested,
        public ?string $remarks = null,
    ) {
        $this->documentId = (int) $document->id;
        $this->controlNo = $document->controlNumber();
        $this->subject = $document->displaySubject();
        $this->classification = $document->classification;
        $this->captureActingAdmin();
    }

    /** Bell entry, plus Web Push when the user has a subscribed device. */
    public function via(object $notifiable): array
    {
        return $this->withWebPush($notifiable);
    }

    /**
     * Bell payload (type document_routed): document snapshot, receiver and
     * sender labels, the requested action and remarks, and the acting
     * administrator when one routed it while acting as the sender.
     */
    public function toDatabase(object $notifiable): array
    {
        $request = mb_strtolower($this->actionRequested);
        // Routed to a person: that person is the only recipient, so "you".
        $where = $this->toType === 'user' ? 'you' : $this->toLabel;

        return $this->withActingAdmin([
            'type' => 'document_routed',
            'document_id' => $this->documentId,
            'control_no' => $this->controlNo,
            'subject' => $this->subject,
            'classification' => $this->classification,
            'to_type' => $this->toType,
            'to_label' => $this->toLabel,
            'from_label' => $this->fromLabel,
            'sender_name' => $this->senderName,
            'action_requested' => $this->actionRequested,
            'remarks' => $this->remarks,
            'message' => "{$this->senderName} routed {$this->controlNo} to {$where} {$request}. Mark it received when the paper copy arrives.",
            'routed_at' => now()->toDateTimeString(),
        ]);
    }

    /** Array form; the same payload as toDatabase(). */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
