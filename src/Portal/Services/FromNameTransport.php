<?php

namespace MM\Aeris\Portal\Services;

use Stringable;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

class FromNameTransport implements Stringable, TransportInterface
{
    /**
     * Decorate a transport so an audience's From name replaces the portal-wide name.
     *
     * @param  TransportInterface  $transport  Underlying sender transport.
     * @param  string  $name  Configured From name.
     * @return void
     */
    public function __construct(private TransportInterface $transport, private string $name) {}

    /**
     * Apply the From name, then send through the underlying transport.
     *
     * @param  RawMessage  $message  Outgoing message.
     * @param  Envelope|null  $envelope  Optional envelope.
     * @return SentMessage|null The sent message.
     */
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($message instanceof Email) {
            $message->from(...array_map(fn (Address $address) => new Address($address->getAddress(), $this->name), $message->getFrom()));
        }

        return $this->transport->send($message, $envelope);
    }

    /**
     * Describe the underlying transport.
     *
     * @return string Transport name.
     */
    public function __toString(): string
    {
        return (string) $this->transport;
    }
}
