<?php

namespace App\Mail;

use App\Models\FacultyThirdPartyInvitation;
use App\Models\FacultyThirdPartyRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FacultyThirdPartyMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public FacultyThirdPartyInvitation $invitation,
        public FacultyThirdPartyRequest $thirdPartyRequest,
        public ?string $dueDate,
        public bool $reminder,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->reminder ? 'Reminder: faculty document requested' : 'Faculty document requested');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.faculty-third-party', text: 'emails.faculty-third-party-plain');
    }

    public function attachments(): array
    {
        if ($this->thirdPartyRequest->pdf_path === null) {
            return [];
        }

        return [Attachment::fromStorageDisk('local', $this->thirdPartyRequest->pdf_path)
            ->as('requested-form.pdf')->withMime('application/pdf')];
    }
}
