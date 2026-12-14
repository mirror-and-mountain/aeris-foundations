<?php

namespace MM\Aeris\Features;

use Illuminate\Http\Request;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\Integrations\Models\Integration as IntegrationRecord;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;

class NativeFeatures
{
    /**
     * Register native extensions through the same API exposed to Composer packages.
     *
     * @param  Features  $features  Application registry.
     * @return void
     */
    public static function register(Features $features): void
    {
        $pages = [];
        foreach ([
            'general' => ['settings.edit', 'pages.settings.navigation.general'],
            'backups' => ['settings.backups', 'pages.settings.navigation.backups'],
            'integrations' => ['settings.integrations', 'pages.settings.navigation.integrations'],
            'features' => ['settings.features', 'pages.settings.navigation.features'],
            'demo' => ['settings.demo', 'pages.settings.demo.title'],
            'logs' => ['settings.logs', 'pages.settings.logs.navigation'],
            'alerts' => ['settings.alerts', 'pages.alerts.title'],
            'api' => ['settings.api', 'pages.settings.api.title'],
        ] as $id => [$route, $label]) {
            $pages[] = new Page($id, Copy::text($label), route: $route,
                visible: $id === 'demo' ? fn (): bool => (bool) PortalSetting::current()->demo_site_enabled : null);
        }
        $features->register(new Feature('aeris.core', 'Aeris', pages: $pages, forms: [
            new Form('user', Copy::text('pages.layout.text-users')),
            new Form('organization', Copy::text('pages.layout.text-organizations')),
            new Form('site', Copy::text('forms.sites.local-creation.create-a-development-site')),
        ]));
        $features->addFilter('forms.site', fn (Form $form, Request $request): Form => new Form($form->id,
            Copy::text($request->routeIs('organizations.*') ? 'forms.sites.organization-creation.create-a-site'
                : 'forms.sites.local-creation.create-a-development-site'), $form->fields), 0, 'aeris.core');
        $features->register(new Feature('aeris.cloudflare', Copy::text('pages.integrations.index.a-cloudflare'), integrations: [
            new Integration('cloudflare', Copy::text('pages.integrations.index.a-cloudflare'), 'aeris::integrations.cloudflare.card',
                function (IntegrationRecord $record): bool {
                    $settings = $record->settings ?? [];
                    if (array_key_exists('connected', $settings)) {
                        return $settings['connected'] === true;
                    }

                    return is_string($settings['account_id'] ?? null)
                        && preg_match('/\A[a-f0-9]{32}\z/i', $settings['account_id']) === 1
                        && filled($record->credentials['token'] ?? null);
                }),
        ]));
        $features->register(new Feature('aeris.customer-portals', Copy::text('pages.customer-portals.feature-title'),
            pages: [
                new Page('plans', Copy::text('pages.customer-portals.plans'), section: 'workspace', route: 'customer-plans.index'),
                new Page('requests', Copy::text('pages.customer-portals.requests'), section: 'workspace', route: 'customer-requests.index',
                    visible: fn (): bool => app(CustomerSettings::class)->values()['plan_mode'] === 'request'),
                new Page('orders', Copy::text('pages.customer-portals.orders'), section: 'workspace', route: 'customer-orders.index',
                    visible: fn (): bool => app(CustomerSettings::class)->values()['plan_mode'] === 'purchase'),
            ],
            settings: [
                new Setting('self_registration', Copy::text('pages.customer-portals.self-registration'), ['boolean'], default: false, type: 'checkbox'),
                new Setting('plan_mode', Copy::text('pages.customer-portals.plan-mode'), ['required'], default: 'request', type: 'select',
                    help: Copy::text('pages.customer-portals.plan-mode-help'),
                    options: ['request' => Copy::text('pages.customer-portals.request-mode'), 'purchase' => Copy::text('pages.customer-portals.purchase-mode')]),
                new Setting('invoice_due_days', Copy::text('pages.customer-portals.invoice-due-days'), ['required', 'integer', 'min:1', 'max:90'],
                    default: 14, type: 'number', help: Copy::text('pages.customer-portals.invoice-due-days-help')),
                new Setting('retention_days', Copy::text('pages.customer-portals.retention-days'), ['required', 'integer', 'min:1', 'max:365'],
                    default: 30, type: 'number', help: Copy::text('pages.customer-portals.retention-days-help')),
            ],
            integrations: [
                new Integration('stripe', 'Stripe', 'aeris::customer.stripe-card',
                    fn (IntegrationRecord $record): bool => $record->enabled && filled($record->credentials['secret_key'] ?? null)
                        && filled($record->credentials['webhook_secret'] ?? null)),
            ],
            enabled: fn (): bool => (bool) PortalSetting::current()->customer_portals_enabled));
    }
}
