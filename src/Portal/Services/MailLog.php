<?php

namespace MM\Aeris\Portal\Services;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Mime\Email;
use Throwable;

class MailLog
{
    /**
     * Audit mail metadata for every transport without recording message bodies.
     *
     * @return void
     */
    public static function observe(): void
    {
        Event::listen(MessageSending::class, fn (MessageSending $event) => self::message('triggered', $event->message));
        Event::listen(MessageSent::class, fn (MessageSent $event) => self::message('processed', $event->message));
    }

    /**
     * Extract the subject, recipients and optional alert correlation identifier.
     *
     * @param  string  $event  Mail lifecycle event.
     * @param  Email  $message  Prepared message, never serialized into the audit log.
     * @return void
     */
    private static function message(string $event, Email $message): void
    {
        $recipients = array_map(fn ($address) => $address->getAddress(),
            array_merge($message->getTo(), $message->getCc(), $message->getBcc()));
        self::record($event, array_values(array_unique($recipients)),
            $message->getHeaders()->get('X-Aeris-Alert')?->getBodyAsString(), $message->getSubject());
    }

    /**
     * Record minimal message metadata in the retained, administrator-only mail channel.
     *
     * @param  string  $event  Queued, triggered, processed, failed or cancelled.
     * @param  array<string>  $recipients  Recipient addresses.
     * @param  string|null  $reference  Alert delivery UUID when available.
     * @param  string|null  $subject  Message subject, without its body or transport data.
     * @return void
     */
    public static function record(string $event, array $recipients, ?string $reference = null, ?string $subject = null): void
    {
        try {
            LocalAuditLog::write('aeris-mail', 'Mail '.$event,
                ['mail_event' => $event, 'recipients' => $recipients, 'reference' => $reference, 'subject' => $subject], $event === 'failed');
        } catch (Throwable) {
            error_log('Aeris mail audit could not be written. Check the aeris-mail channel and storage permissions.');
        }
    }
}
