<?php

namespace MM\Aeris\Portal\Services;

use Closure;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\MailSender;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;

class PortalMail
{
    public const AUDIENCES = ['operator', 'customer'];

    public const DEFAULT = 'default';

    /**
     * List senders operators can choose, starting with Laravel's configured mailer.
     *
     * @return array<string, string> Sender identifiers mapped to display names.
     */
    public function senders(): array
    {
        $options = [self::DEFAULT => Copy::text('pages.settings.mail.default-sender', ['driver' => (string) config('mail.default')])];
        foreach (app(Features::class)->mailers() as $id => $sender) {
            if ($this->available($sender)) {
                $options[$id] = $sender->title;
            }
        }

        return $options;
    }

    /**
     * Read the sender selected for an audience.
     *
     * @param  string  $audience  Operator or customer.
     * @return string Sender identifier.
     */
    public function selected(string $audience): string
    {
        $this->assertAudience($audience);
        $id = PortalSetting::current()->{$audience.'_mailer'};

        return is_string($id) && $id !== '' ? $id : self::DEFAULT;
    }

    /**
     * Resolve a registered sender from an enabled feature.
     *
     * @param  string  $id  Sender identifier.
     * @return MailSender|null The sender, or null when it is not registered.
     */
    public function sender(string $id): ?MailSender
    {
        return app(Features::class)->mailers()[$id] ?? null;
    }

    /**
     * Explain why an audience's selected sender cannot send mail.
     *
     * @param  string  $audience  Operator or customer.
     * @return string|null Display-safe warning, or null when the sender is usable.
     */
    public function problem(string $audience): ?string
    {
        $id = $this->selected($audience);
        if ($id === self::DEFAULT) {
            return null;
        }
        $sender = $this->sender($id);
        if ($sender === null || ! $this->available($sender)) {
            return Copy::text('messages.mail.sender-unavailable', ['sender' => $sender?->title ?? $id]);
        }

        return null;
    }

    /**
     * Run a sender's live check before it is selected.
     *
     * @param  string  $id  Sender identifier.
     * @return void
     */
    public function verify(string $id): void
    {
        if ($id === self::DEFAULT) {
            return;
        }
        $sender = $this->sender($id);
        if ($sender === null || ! $this->available($sender)) {
            throw new TransportException(Copy::text('messages.mail.sender-unavailable', ['sender' => $sender?->title ?? $id]));
        }
        if ($sender->verify !== null) {
            ($sender->verify)();
        }
    }

    /**
     * Build the mailer for an audience, failing rather than falling back when its sender is unusable.
     *
     * @param  string  $audience  Operator or customer.
     * @return Mailer The configured mailer.
     */
    public function mailer(string $audience): Mailer
    {
        return Mail::mailer($this->configure($audience));
    }

    /**
     * Configure an audience's named Laravel mailer and return its name.
     *
     * @param  string  $audience  Operator or customer.
     * @return string The Laravel mailer name.
     */
    public function configure(string $audience): string
    {
        $settings = PortalSetting::current();
        $id = $this->selected($audience);
        if ($id === self::DEFAULT) {
            $this->defaultMailerName();
        } else {
            $sender = $this->sender($id);
            if ($sender === null || ! $this->available($sender)) {
                throw new TransportException(Copy::text('messages.mail.sender-unavailable', ['sender' => $sender?->title ?? $id]));
            }
        }
        $config = ['transport' => 'aeris-sender', 'sender' => $id];
        $address = $settings->{$audience.'_mail_from'} ?: config('mail.from.address');
        if (! is_string($address) || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new TransportException(Copy::text('messages.mail.from-missing'));
        }
        $config['from'] = ['address' => $address, 'name' => $settings->portal_name];
        $config['from_name'] = $settings->{$audience.'_mail_from_name'} ?: null;
        $name = 'aeris-'.$audience;
        config(['mail.mailers.'.$name => $config]);
        Mail::purge($name);

        return $name;
    }

    /**
     * Send a plain-text message to an audience.
     *
     * @param  string  $audience  Operator or customer.
     * @param  string  $text  Message body.
     * @param  Closure  $callback  Recipient and subject.
     * @return void
     */
    public function raw(string $audience, #[\SensitiveParameter] string $text, Closure $callback): void
    {
        $this->mailer($audience)->raw($text, $callback);
    }

    /**
     * Build the transport for a sender, used by the aeris-sender mail driver; the default sender shares Laravel's default mailer transport.
     *
     * @param  string  $id  Sender identifier.
     * @param  string|null  $fromName  Audience From name overriding the portal name, if configured.
     * @return TransportInterface The sender's transport.
     */
    public function transport(string $id, ?string $fromName = null): TransportInterface
    {
        if ($fromName !== null) {
            return new FromNameTransport($this->transport($id), $fromName);
        }
        if ($id === self::DEFAULT) {
            return app('mail.manager')->mailer($this->defaultMailerName())->getSymfonyTransport();
        }
        $sender = $this->sender($id);
        if ($sender === null || ! $this->available($sender)) {
            throw new TransportException(Copy::text('messages.mail.sender-unavailable', ['sender' => $sender?->title ?? $id]));
        }
        $transport = ($sender->transport)();
        if (! $transport instanceof TransportInterface) {
            throw new TransportException(Copy::text('messages.mail.sender-unavailable', ['sender' => $sender->title]));
        }

        return $transport;
    }

    /**
     * Evaluate a sender's availability without letting provider errors escape.
     *
     * @param  MailSender  $sender  Registered sender.
     * @return bool Whether the sender can be offered.
     */
    private function available(MailSender $sender): bool
    {
        try {
            return ($sender->available)() === true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Resolve Laravel's configured default mailer, whose transport the default sender shares.
     *
     * @return string The default mailer name.
     */
    private function defaultMailerName(): string
    {
        $name = config('mail.default');
        if (! is_string($name) || str_starts_with($name, 'aeris-') || ! is_array(config('mail.mailers.'.$name))) {
            throw new TransportException(Copy::text('messages.mail.default-missing'));
        }

        return $name;
    }

    /**
     * Reject unknown audiences.
     *
     * @param  string  $audience  Requested audience.
     * @return void
     */
    private function assertAudience(string $audience): void
    {
        if (! in_array($audience, self::AUDIENCES, true)) {
            throw new InvalidArgumentException('Unknown mail audience: '.$audience);
        }
    }
}
