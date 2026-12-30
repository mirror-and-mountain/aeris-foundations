<?php

namespace MM\Aeris\Alerts\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertDelivery;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\PortalLocale;

class AlertMessage extends Mailable
{
    /**
     * Prepare an immutable, non-secret event snapshot for the current recipient.
     *
     * @param  AlertDelivery  $delivery  Leased outbox delivery.
     * @return void
     */
    public function __construct(public AlertDelivery $delivery)
    {
        $this->locale(PortalLocale::configured());
    }

    /**
     * Build a subject from editable event copy, not remote diagnostics.
     *
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return $this->withLocale($this->locale, fn () => new Envelope(subject: Copy::text('messages.alerts.subject', [
            'portal' => config('aeris.name'), 'event' => AlertType::from($this->delivery->type)->label(),
        ])));
    }

    /**
     * Render a concise email with a portal link for authorized inspection.
     *
     * @return Content
     */
    public function content(): Content
    {
        $context = $this->delivery->context;
        foreach (['account', 'account_email', 'organization', 'site', 'environment', 'pool', 'address', 'occurred_at', 'ends_at'] as $field) {
            if (isset($context[$field])) {
                $context[$field] = addcslashes(str_replace(["\r", "\n"], ' ', $context[$field]), '\\`*_{}[]()#+-.!|~');
            }
        }

        $customer = $this->delivery->audience === 'customer' || $this->delivery->portal_user_id !== null;
        $type = AlertType::from($this->delivery->type);
        $organizationId = $this->delivery->organization_id;
        $siteId = isset($this->delivery->context['site_id']) ? $this->delivery->context['site_id'] : null;

        $required = $customer ? $type->customerRequired() : $type->operatorRequired();

        return new Content(markdown: 'aeris::alerts.email', with: [
            'heading' => $type->label(),
            'context' => $context,
            'billing' => $type->billing(),
            'required' => $required,
            'portalUrl' => match (true) {
                ! $customer && isset($context['pool_id']) => route('infrastructure.runs.index', $context['pool_id']),
                ! $customer && $organizationId !== null && $type->billing() => route('organizations.settings', ['organization' => $organizationId, 'section' => 'billing']),
                ! $customer && $organizationId !== null && $siteId === null => route('organizations.show', $organizationId),
                ! $customer => route('sites.index'),
                $type->billing() => route('customer.billing.show', $organizationId),
                $siteId !== null => route('customer.sites.show', [$organizationId, $siteId]),
                default => route('customer.organizations.show', $organizationId),
            },
            'preferencesUrl' => match (true) {
                ! $customer && ! $required && $organizationId !== null && $type->category()->site()
                    && ! in_array($type, AlertType::portalOptional(), true) => route('organizations.settings', [
                        'organization' => $organizationId, 'section' => 'notifications',
                    ]).'#operator-notifications',
                ! $customer => route('settings.mail').'#email-alerts',
                $required => route('customer.organizations.settings', ['organization' => $organizationId, 'section' => 'billing']).'#billing-contact',
                $siteId === null => route('customer.organizations.settings', ['organization' => $organizationId, 'section' => 'notifications']).'#notifications',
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
