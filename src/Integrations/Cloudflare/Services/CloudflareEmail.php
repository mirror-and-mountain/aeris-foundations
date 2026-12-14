<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Illuminate\Mail\Mailer;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Support\Copy;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class CloudflareEmail
{
    /**
     * Check the saved token's SMTP authentication without sending an email.
     *
     * @param  Integration  $integration  Connected Cloudflare account.
     * @return void
     */
    public function verify(Integration $integration): void
    {
        $token = $this->token($integration);
        $transport = new CloudflareSmtpCheck($token);
        try {
            $transport->start();
            $transport->stop();
        } catch (TransportExceptionInterface) {
            throw new TransportException(Copy::text('messages.integrations.management.cloudflare-email-check-failed'));
        }
    }

    /**
     * Build an isolated alert mailer, or use Laravel's configured mailer when disabled.
     *
     * @return Mailer|null The Cloudflare mailer when enabled.
     */
    public function mailer(): ?Mailer
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        if ($integration === null || ($integration->settings['email_enabled'] ?? false) !== true) {
            return null;
        }

        return $this->buildMailer($integration, 'email_from', 'aeris-cloudflare-alerts');
    }

    /**
     * Build an isolated customer mailer when customer notifications are enabled.
     *
     * @return Mailer|null The Cloudflare customer mailer when enabled.
     */
    public function customerMailer(): ?Mailer
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        if ($integration === null || ($integration->settings['customer_email_enabled'] ?? false) !== true) {
            return null;
        }

        return $this->buildMailer($integration, 'customer_email_from', 'aeris-cloudflare-customers');
    }

    /**
     * Build a mailer from a connected account and the selected sender.
     *
     * @param  Integration  $integration  Connected Cloudflare account.
     * @param  string  $fromKey  Sender setting.
     * @param  string  $name  Isolated mailer name.
     * @return Mailer The configured mailer.
     */
    private function buildMailer(Integration $integration, string $fromKey, string $name): Mailer
    {
        $account = $integration->settings['account_id'] ?? null;
        $from = $integration->settings[$fromKey] ?? null;
        if (! $integration->connected() || ($integration->settings['cleanup_pending'] ?? false)
            || ! is_string($account) || ! preg_match('/\A[a-f0-9]{32}\z/i', $account)
            || ! is_string($from) || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new TransportException(Copy::text('messages.integrations.management.cloudflare-email-incomplete'));
        }
        $mailer = new Mailer($name, app('view'),
            new CloudflareEmailTransport(strtolower($account), $this->token($integration)), app('events'));
        $mailer->alwaysFrom($from);

        return $mailer;
    }

    /**
     * Require the connected account's saved API token.
     *
     * @param  Integration  $integration  Connected account.
     * @return string Validated token.
     */
    private function token(Integration $integration): string
    {
        $token = $integration->credentials['token'] ?? null;
        if (! is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new TransportException(Copy::text('messages.integrations.management.cloudflare-email-incomplete'));
        }

        return $token;
    }
}
