<?php

namespace App\Notifications;

use App\Models\Document;
use App\Notifications\Concerns\RecordsActingAdmin;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A document was returned to its previous holder. Sent by
 * DocumentRoutingController@return, after the return is committed, to the
 * people Document::notifyRecipients() picks for that holder (the person,
 * or the members and heads of the unit), with the reason given.
 *
 * Stores ids and labels only; NotificationPresenter builds the link
 * (documents.show) and the title when the notification is shown.
 */
class DocumentReturned extends Notification implements ShouldQueue
{
    use Queueable, RecordsActingAdmin, SendsWebPush;

    // Snapshot of the document taken when the return is recorded; the model
    // itself is not kept on the notification.
    public int $documentId;

    public string $controlNo;

    public string $subject;

    public ?string $classification;

    /**
     * Arguments come from the DocumentRouting hop that records the return.
     *
     * @param  ?string  $toType  hop to_type of the holder it went back to ('user' for a person)
     * @param  string  $toLabel  name of that person or unit
     * @param  ?string  $fromLabel  who returned it; null when the hop has no from_type
     * @param  string  $reason  the return reason typed by the sender (stored as remarks)
     */
    public function __construct(
        Document $document,
        public ?string $toType,
        public string $toLabel,
        public ?string $fromLabel,
        public string $senderName,
        public string $reason,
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
     * Bell payload (type document_returned): document snapshot, holder and
     * sender labels, the reason as remarks, and the acting administrator
     * when one returned it while acting as the sender.
     */
    public function toDatabase(object $notifiable): array
    {
        $from = $this->fromLabel ? " from {$this->fromLabel}" : '';

        return $this->withActingAdmin([
            'type' => 'document_returned',
            'document_id' => $this->documentId,
            'control_no' => $this->controlNo,
            'subject' => $this->subject,
            'classification' => $this->classification,
            'to_type' => $this->toType,
            'to_label' => $this->toLabel,
            'from_label' => $this->fromLabel,
            'sender_name' => $this->senderName,
            'remarks' => $this->reason,
            'message' => "{$this->senderName} returned {$this->controlNo}{$from}. Mark it received, then act on the reason given.",
            'returned_at' => now()->toDateTimeString(),
        ]);
    }

    /** Array form; the same payload as toDatabase(). */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
