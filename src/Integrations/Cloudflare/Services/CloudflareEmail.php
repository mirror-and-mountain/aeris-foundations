<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Support\Copy;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;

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
     * Check the saved token can send email and record the result for the Mail settings senders.
     *
     * @return bool Whether Cloudflare email sending is available.
     */
    public function check(): bool
    {
        return app(CloudflareSettingsLock::class)->synchronized(function (): bool {
            $integration = Integration::where('provider', 'cloudflare')->firstOrFail();
            if (! $integration->connected()) {
                throw new TransportException(Copy::text('messages.integrations.management.cloudflare-email-incomplete'));
            }
            try {
                $this->verify($integration);
                $available = true;
            } catch (TransportExceptionInterface $exception) {
                $available = false;
                $failure = $exception;
            }
            $integration->settings = array_replace($integration->settings ?? [], ['email_available' => $available,
                'email_checked_at' => now()->toIso8601String()]);
            $integration->saveOrFail();
            if (isset($failure)) {
                throw $failure;
            }

            return $available;
        }, 'email', 'messages.integrations.management.cloudflare-settings-are-being-updated-refresh-this');
    }

    /**
     * Determine, without network calls, whether Cloudflare should be offered as a mail sender.
     *
     * @return bool Whether the connected token has not failed its latest email check.
     */
    public function available(): bool
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        $settings = $integration?->settings ?? [];

        return $integration !== null && $integration->connected() && ($settings['cleanup_pending'] ?? false) !== true
            && ($settings['email_available'] ?? null) !== false;
    }

    /**
     * Build the Cloudflare email transport from the connected account.
     *
     * @return TransportInterface The transport.
     */
    public function transport(): TransportInterface
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        $account = $integration?->settings['account_id'] ?? null;
        if ($integration === null || ! $integration->connected() || ($integration->settings['cleanup_pending'] ?? false)
            || ! is_string($account) || ! preg_match('/\A[a-f0-9]{32}\z/i', $account)) {
            throw new TransportException(Copy::text('messages.integrations.management.cloudflare-email-incomplete'));
        }

        return new CloudflareEmailTransport(strtolower($account), $this->token($integration));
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
