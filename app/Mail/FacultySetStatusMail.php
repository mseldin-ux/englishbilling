<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FacultySetStatusMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array{faculty_name: string, faculty_email: string, due_date: string, missing: array<int, string>, awaiting_review: array<int, string>}>  $facultyRows
     */
    public function __construct(
        public string $setName,
        public array $facultyRows,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Incomplete faculty documents: '.$this->setName);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.faculty-set-status',
            text: 'emails.faculty-set-status-plain',
            with: [
                'setName' => $this->setName,
                'facultyRows' => $this->facultyRows,
            ],
        );
    }
}
