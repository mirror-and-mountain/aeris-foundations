<?php

namespace MM\Aeris\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class UserEmailVerificationMail extends Mailable
{
    use Queueable;

    /**
     * Create the service with its dependencies.
     *
     * @param  string  $verificationUrl
     * @return void
     */
    public function __construct(public string $verificationUrl) {}

    /**
     * Envelope.
     *
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Verify your Aeris email');
    }

    /**
     * Content.
     *
     * @return Content
     */
    public function content(): Content
    {
        return new Content(text: 'mail.user-email-verification');
    }
}
