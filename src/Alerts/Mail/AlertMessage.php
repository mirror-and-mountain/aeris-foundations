<?php

namespace MM\Aeris\Alerts\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertDelivery;
use MM\Aeris\Support\Copy;

class AlertMessage extends Mailable
{
    /**
     * Prepare an immutable, non-secret event snapshot for the current recipient.
     *
     * @param  AlertDelivery  $delivery  Leased outbox delivery.
     * @return void
     */
    public function __construct(public AlertDelivery $delivery) {}

    /**
     * Build a subject from editable event copy, not remote diagnostics.
     *
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: Copy::text('messages.alerts.subject', [
            'portal' => config('aeris.name'), 'event' => AlertType::from($this->delivery->type)->label(),
        ]));
    }

    /**
     * Render a concise email with a portal link for authorized inspection.
     *
     * @return Content
     */
    public function content(): Content
    {
        $context = $this->delivery->context;
        foreach (['account', 'account_email', 'site', 'environment', 'occurred_at'] as $field) {
            if (isset($context[$field])) {
                $context[$field] = addcslashes(str_replace(["\r", "\n"], ' ', $context[$field]), '\\`*_{}[]()#+-.!|~');
            }
        }

        $customer = $this->delivery->audience === 'customer' || $this->delivery->portal_user_id !== null;

        return new Content(markdown: 'aeris::alerts.email', with: [
            'heading' => AlertType::from($this->delivery->type)->label(),
            'context' => $context,
            'portalUrl' => $customer ? route('customer.organizations.show', $this->delivery->organization_id) : route('sites.index'),
            'preferencesUrl' => $customer ? route('customer.alerts.show', $this->delivery->organization_id)
                : ($this->delivery->organization_id === null
                    ? route('settings.mail').'#email-alerts' : route('organizations.alerts', $this->delivery->organization_id)),
        ]);
    }

    /**
     * Correlate transport attempts with the durable delivery without exposing secrets.
     *
     * @return Headers
     */
    public function headers(): Headers
    {
        return new Headers(text: ['X-Aeris-Alert' => $this->delivery->id]);
    }
}
