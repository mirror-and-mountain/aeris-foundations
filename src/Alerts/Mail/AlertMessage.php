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
        foreach (['account', 'account_email', 'site', 'environment', 'occurred_at', 'invoice', 'amount', 'due_at', 'ends_at', 'card'] as $field) {
            if (isset($context[$field])) {
                $context[$field] = addcslashes(str_replace(["\r", "\n"], ' ', $context[$field]), '\\`*_{}[]()#+-.!|~');
            }
        }

        $customer = $this->delivery->audience === 'customer' || $this->delivery->portal_user_id !== null;
        $type = AlertType::from($this->delivery->type);
        $organizationId = $this->delivery->organization_id;
        $siteId = isset($this->delivery->context['site_id']) ? $this->delivery->context['site_id'] : null;

        return new Content(markdown: 'aeris::alerts.email', with: [
            'heading' => $type->label(),
            'context' => $context,
            'billing' => $type->billing(),
            'portalUrl' => match (true) {
                ! $customer => route('sites.index'),
                $type->billing() => route('customer.billing.show', $organizationId),
                $siteId !== null => route('customer.sites.show', [$organizationId, $siteId]),
                default => route('customer.organizations.show', $organizationId),
            },
            'preferencesUrl' => match (true) {
                ! $customer => $organizationId === null ? route('settings.mail').'#email-alerts' : route('organizations.alerts', $organizationId),
                $type->billing() || $siteId === null => route('customer.organizations.settings', ['organization' => $organizationId, 'section' => 'billing']).'#billing-alerts',
                default => route('customer.sites.show', [$organizationId, $siteId]).'#site-alerts',
            },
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
