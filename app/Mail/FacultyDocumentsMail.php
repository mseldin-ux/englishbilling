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

    /** @param array<int, array{name: string, due_date: string}> $documents */
    public function __construct(
        public string $facultyName,
        public string $uploadUrl,
        public DateTimeInterface $expiresAt,
        public array $documents,
        public bool $reminder = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->reminder
            ? 'Reminder: faculty documents are still needed'
            : 'Faculty documents are requested');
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
            ],
        );
    }
}
