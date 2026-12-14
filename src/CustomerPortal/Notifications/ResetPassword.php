<?php

namespace MM\Aeris\CustomerPortal\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use MM\Aeris\CustomerPortal\Models\PortalUser;

class ResetPassword extends Notification
{
    /**
     * Store the short-lived reset token for this notification only.
     *
     * @param  string  $token  Broker-generated token.
     * @return void
     */
    public function __construct(#[\SensitiveParameter] private string $token) {}

    /**
     * Send through the configured mail transport.
     *
     * @param  PortalUser  $notifiable  Customer recipient.
     * @return array<int, string>
     */
    public function via(PortalUser $notifiable): array
    {
        return [CustomerMailChannel::class];
    }

    /**
     * Create the customer-only password reset message.
     *
     * @param  PortalUser  $notifiable  Customer recipient.
     * @return MailMessage
     */
    public function toMail(PortalUser $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Reset your customer portal password')
            ->line('A password reset was requested for your customer account.')
            ->action('Reset password', route('customer.password.reset', ['token' => $this->token, 'email' => $notifiable->email]))
            ->line('If you did not request this, no action is required.');
    }
}
