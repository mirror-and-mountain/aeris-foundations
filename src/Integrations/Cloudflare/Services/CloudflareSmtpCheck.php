<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

class CloudflareSmtpCheck extends EsmtpTransport
{
    private bool $authenticated = false;

    /**
     * Configure Cloudflare's implicit-TLS submission endpoint.
     *
     * @param  string  $token  Cloudflare API token.
     * @return void
     */
    public function __construct(#[\SensitiveParameter] string $token)
    {
        parent::__construct('smtp.mx.cloudflare.net', 465, true);
        $this->setUsername('api_token');
        $this->setPassword($token);
        $stream = $this->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(10);
        }
    }

    /**
     * Require an actual successful AUTH response, not merely an open SMTP connection.
     *
     * @return void
     */
    public function start(): void
    {
        $this->authenticated = false;
        parent::start();
        if (! $this->authenticated) {
            $this->stop();
            throw new TransportException('Cloudflare did not confirm SMTP authentication.');
        }
    }

    /**
     * Track the successful SMTP authentication exchange without recording credentials.
     *
     * @param  string  $command  SMTP command.
     * @param  array<int>  $codes  Expected response codes.
     * @return string SMTP response.
     */
    public function executeCommand(string $command, array $codes): string
    {
        $response = parent::executeCommand($command, $codes);
        if ($codes === [235]) {
            $this->authenticated = true;
        }

        return $response;
    }
}
