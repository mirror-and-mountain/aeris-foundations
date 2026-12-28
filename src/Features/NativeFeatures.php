<?php

namespace MM\Aeris\Features;

use Illuminate\Contracts\Filesystem\Filesystem;
use MM\Aeris\CustomerPortal\Rules\AtLeastOnePaymentMethod;
use MM\Aeris\CustomerPortal\ServiceTypes\WebHosting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEmail;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Models\Integration as IntegrationRecord;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;
use Symfony\Component\Mailer\Transport\TransportInterface;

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
            'features' => ['settings.features', 'pages.settings.navigation.features'],
            'mail' => ['settings.mail', 'pages.settings.navigation.mail'],
            'integrations' => ['settings.integrations', 'pages.settings.navigation.integrations'],
            'backups' => ['settings.backups', 'pages.settings.navigation.backups'],
            'logs' => ['settings.logs', 'pages.settings.logs.navigation'],
            'api' => ['settings.api', 'pages.settings.api.title'],
            'demo' => ['settings.demo', 'pages.settings.demo.title'],
        ] as $id => [$route, $label]) {
            $pages[] = new Page($id, Copy::text($label), route: $route,
                visible: $id === 'demo' ? fn (): bool => (bool) PortalSetting::current()->demo_site_enabled : null);
        }
        $features->register(new Feature('aeris.core', 'Aeris', pages: $pages, forms: [
            new Form('user', Copy::text('pages.layout.text-users')),
            new Form('organization', Copy::text('pages.layout.text-organizations')),
            new Form('site', Copy::text('forms.sites.organization-creation.create-a-site')),
        ]));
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
        ], mailers: [
            new MailSender('cloudflare', Copy::text('pages.settings.mail.cloudflare-sender'),
                fn (): bool => app(CloudflareEmail::class)->available(),
                fn (): TransportInterface => app(CloudflareEmail::class)->transport(),
                function (): void {
                    app(CloudflareEmail::class)->check();
                }),
        ], backupStorage: [
            new BackupStorage('cloudflare-r2', Copy::text('pages.integrations.cloudflare.r2-storage-title'),
                fn (): array => app(CloudflareR2Storage::class)->locations(),
                fn (string $handle): bool => app(CloudflareR2Storage::class)->owns($handle),
                fn (string $handle): string => app(CloudflareR2Storage::class)->locationLabel($handle),
                fn (string $handle): Filesystem => app(CloudflareR2Storage::class)->disk($handle),
                function (string $handle): void {
                    app(CloudflareR2Storage::class)->assertPrivate($handle);
                }),
        ]));
        $features->register(new Feature('aeris.stripe', 'Stripe', integrations: [
            new Integration('stripe', 'Stripe', 'aeris::customer.stripe-card',
                fn (IntegrationRecord $record): bool => $record->enabled && filled($record->credentials['secret_key'] ?? null)
                    && filled($record->credentials['webhook_secret'] ?? null)),
        ]));
        $features->register(new Feature('aeris.github', 'GitHub', integrations: [
            new Integration('github', Copy::text('pages.integrations.github.title'), 'aeris::integrations.github.card',
                fn (IntegrationRecord $record): bool => $record->enabled && filled($record->settings['app_id'] ?? null)
                    && filled($record->settings['installation_id'] ?? null) && filled($record->credentials['private_key'] ?? null)),
        ]));
        $features->register(new Feature('aeris.analytics', Copy::text('pages.integrations.umami.title'), integrations: [
            new Integration('umami', 'Umami', 'aeris::integrations.umami.card',
                fn (IntegrationRecord $record): bool => $record->enabled && filled($record->settings['url'] ?? null)
                    && filled($record->settings['public_url'] ?? null) && filled($record->settings['username'] ?? null)
                    && filled($record->credentials['password'] ?? null)),
        ]));
        $features->register(new Feature('aeris.web-hosting', Copy::text('pages.services.web-hosting.title'),
            enabled: fn (): bool => PortalSetting::current()->web_hosting_enabled ?? true));
        $features->register(new Feature('aeris.customer-services', Copy::text('pages.customer-portals.feature-title'),
            pages: [
                new Page('customers', Copy::text('pages.customers.title'), section: 'services', route: 'management.customers.index', icon: 'users'),
                new Page('plans', Copy::text('pages.customer-portals.plans'), section: 'services', route: 'customer-plans.home',
                    visible: fn (): bool => app(Features::class)->serviceTypes() !== [], icon: 'plans'),
                new Page('orders', Copy::text('pages.customer-portals.orders'), section: 'services', route: 'customer-orders.index', icon: 'orders'),
                new Page('subscriptions', Copy::text('pages.customer-portals.subscriptions'), section: 'services', route: 'customer-subscriptions.index', icon: 'subscriptions'),
            ],
            serviceTypes: [WebHosting::definition()],
            settings: [
                new Setting('self_registration', Copy::text('pages.customer-portals.self-registration'), ['boolean'], default: false, type: 'checkbox'),
                new Setting('allow_pay_by_subscription', Copy::text('pages.customer-portals.allow-pay-by-subscription'), ['boolean'],
                    default: true, type: 'checkbox', help: Copy::text('pages.customer-portals.allow-pay-by-subscription-help')),
                new Setting('allow_pay_by_invoice', Copy::text('pages.customer-portals.allow-pay-by-invoice'), ['boolean', new AtLeastOnePaymentMethod],
                    default: false, type: 'checkbox', help: Copy::text('pages.customer-portals.allow-pay-by-invoice-help')),
                new Setting('invoice_due_days', Copy::text('pages.customer-portals.invoice-due-days'), ['required', 'integer', 'min:1', 'max:90'],
                    default: 14, type: 'number', help: Copy::text('pages.customer-portals.invoice-due-days-help')),
            ],
            enabled: fn (): bool => (bool) PortalSetting::current()->customer_portals_enabled));
    }
}
