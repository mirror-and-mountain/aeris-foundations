<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

class CloudflareEmailTransport extends AbstractTransport
{
    /**
     * Configure the account and credential used for one Cloudflare mailer.
     *
     * @param  string  $account  Cloudflare account identifier.
     * @param  string  $token  Cloudflare API token.
     * @return void
     */
    public function __construct(private string $account, #[\SensitiveParameter] private string $token)
    {
        parent::__construct();
    }

    /**
     * Submit a rendered MIME message and require Cloudflare to accept its recipient.
     *
     * @param  SentMessage  $message  Prepared message and SMTP envelope.
     * @return void
     */
    protected function doSend(SentMessage $message): void
    {
        $envelope = $message->getEnvelope();
        $recipients = array_map(fn ($address) => $address->getAddress(), $envelope->getRecipients());
        try {
            $response = Http::timeout(20)->withToken($this->token)->acceptJson()->post(
                'https://api.cloudflare.com/client/v4/accounts/'.$this->account.'/email/sending/send_raw',
                ['from' => $envelope->getSender()->getAddress(), 'recipients' => $recipients,
                    'mime_message' => $message->toString()],
            );
        } catch (ConnectionException) {
            Log::warning('Cloudflare email submission failed.', ['reason' => 'connection']);
            throw new TransportException('Cloudflare email submission could not be confirmed.');
        }
        $result = $response->json('result');
        $validLists = is_array($result);
        foreach (['delivered', 'queued', 'permanent_bounces', 'suppressed_recipients'] as $field) {
            $list = $result[$field] ?? null;
            if (! is_array($list) || ! array_is_list($list) || count(array_filter($list, 'is_string')) !== count($list)) {
                $validLists = false;
                break;
            }
        }
        if (! $response->successful() || $response->json('success') !== true || ! is_array($result)
            || ! is_string($result['message_id'] ?? null) || $result['message_id'] === ''
            || ! $validLists
            || $result['permanent_bounces'] !== [] || $result['suppressed_recipients'] !== []
            || array_diff($recipients, array_merge($result['delivered'], $result['queued'])) !== []) {
            $reason = $response->json('errors.0.message');
            $knownReasons = [
                'email.sending.error.invalid_request_schema',
                'email.sending.error.email.invalid',
                'email.sending.error.email.no_content_length',
                'email.sending.error.email.too_big',
                'email.sending.error.email.recipient_suppressed',
                'email.sending.error.email.sending_disabled',
                'email.sending.error.email.sender_not_configured',
                'email.sending.error.email.account_suspended',
                'email.sending.error.email.recipient_plan_restricted',
                'email.sending.error.email.sending_not_ready',
                'email.sending.error.throttled',
                'email.sending.error.internal_server',
                'email.sending.error.authentication.upstream',
            ];
            Log::warning('Cloudflare email submission failed.', [
                'http_status' => $response->status(),
                'reason' => in_array($reason, $knownReasons, true) ? $reason : 'unconfirmed',
                'suppressed' => $validLists && $result['suppressed_recipients'] !== [],
                'bounced' => $validLists && $result['permanent_bounces'] !== [],
            ]);
            throw new TransportException('Cloudflare did not confirm acceptance of the email recipient. Check Email Sending settings and delivery logs.');
        }
    }

    /**
     * Identify the transport without exposing its credential.
     *
     * @return string Safe transport name.
     */
    public function __toString(): string
    {
        return 'cloudflare-email';
    }
}
