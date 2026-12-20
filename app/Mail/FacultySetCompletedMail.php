<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FacultySetCompletedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $facultyName,
        public string $setName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Faculty documents complete: '.$this->setName);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.faculty-set-completed',
            text: 'emails.faculty-set-completed-plain',
            with: ['facultyName' => $this->facultyName, 'setName' => $this->setName],
        );
    }
}
