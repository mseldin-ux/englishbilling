<?php

namespace App\Mail;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FacultyDocumentsMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<int, array{name: string, due_date: string, pending_recommenders: array<int, string>, responses_needed: int|null}> $documents */
    public function __construct(
        public string $facultyName,
        public string $uploadUrl,
        public DateTimeInterface $expiresAt,
        public array $documents,
        public bool $reminder = false,
        public ?string $invitationSubject = null,
        public ?string $invitationMessage = null,
        public array $otherPendingRecommenders = [],
        public bool $requirementsChanged = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->requirementsChanged ? 'Your faculty document requirements have changed' : ($this->reminder
            ? 'Reminder: faculty documents are still needed'
            : ($this->invitationSubject ?: 'Faculty documents are requested')));
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.faculty-documents',
            text: 'emails.faculty-documents-plain',
            with: [
                'facultyName' => $this->facultyName,
                'uploadUrl' => $this->uploadUrl,
                'expiresAt' => $this->expiresAt,
                'documents' => $this->documents,
                'reminder' => $this->reminder,
                'invitationMessage' => $this->invitationMessage,
                'otherPendingRecommenders' => $this->otherPendingRecommenders,
                'requirementsChanged' => $this->requirementsChanged,
            ],
        );
    }
}
