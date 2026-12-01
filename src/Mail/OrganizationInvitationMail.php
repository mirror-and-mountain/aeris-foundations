<?php

namespace MM\Aeris\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OrganizationInvitationMail extends Mailable
{
    use Queueable;

    /**
     * Create the service with its dependencies.
     *
     * @param  string  $organizationName
     * @param  string  $invitationUrl
     * @return void
     */
    public function __construct(public string $organizationName, public string $invitationUrl) {}

    /**
     * Envelope.
     *
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Aeris invitation');
    }

    /**
     * Content.
     *
     * @return Content
     */
    public function content(): Content
    {
        return new Content(text: 'mail.organization-invitation');
    }
}
