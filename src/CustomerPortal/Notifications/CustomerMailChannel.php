<?php

namespace MM\Aeris\CustomerPortal\Notifications;

use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEmail;

class CustomerMailChannel extends MailChannel
{
    /**
     * Send the customer notification through its selected transport.
     *
     * @param  mixed  $notifiable  Customer recipient.
     * @param  Notification  $notification  Customer notification.
     * @return SentMessage|null
     */
    public function send($notifiable, Notification $notification)
    {
        $mailer = app(CloudflareEmail::class)->customerMailer();
        if ($mailer === null) {
            return parent::send($notifiable, $notification);
        }

        $message = $notification->toMail($notifiable);
        if (! $notifiable->routeNotificationFor('mail', $notification)) {
            return null;
        }

        return $mailer->send($this->buildView($message),
            array_merge($message->data(), $this->additionalMessageData($notification)),
            $this->messageBuilder($notifiable, $notification, $message));
    }
}
