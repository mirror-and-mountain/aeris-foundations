<?php

namespace MM\Aeris\Alerts;

use MM\Aeris\Support\Copy;

enum AlertType: string
{
    case UserCreated = 'user.created';
    case PasswordChanged = 'user.password_changed';
    case EnvironmentCreated = 'environment.created';
    case EnvironmentDeleted = 'environment.deleted';
    case StartSucceeded = 'start.succeeded';
    case StartFailed = 'start.failed';
    case StopSucceeded = 'stop.succeeded';
    case StopFailed = 'stop.failed';
    case ProvisioningSucceeded = 'provisioning.succeeded';
    case ProvisioningFailed = 'provisioning.failed';
    case CloneSucceeded = 'clone.succeeded';
    case CloneFailed = 'clone.failed';
    case SyncSucceeded = 'sync.succeeded';
    case SyncFailed = 'sync.failed';
    case BackupSucceeded = 'backup.succeeded';
    case BackupFailed = 'backup.failed';
    case RestoreSucceeded = 'restore.succeeded';
    case RestoreFailed = 'restore.failed';
    case EnvironmentDown = 'environment.down';
    case EnvironmentRecovered = 'environment.recovered';
    case BillingInvoiceIssued = 'billing.invoice_issued';
    case BillingPaymentSucceeded = 'billing.payment_succeeded';
    case BillingPaymentFailed = 'billing.payment_failed';
    case BillingInvoiceOverdue = 'billing.invoice_overdue';
    case BillingSubscriptionCancelled = 'billing.subscription_cancelled';
    case BillingCardExpiring = 'billing.card_expiring';

    /**
     * Resolve the shared, host-customisable event label.
     *
     * @return string
     */
    public function label(): string
    {
        return Copy::text('pages.alerts.events.'.str_replace('.', '-', $this->value));
    }

    /**
     * Identify account events restricted to super administrators.
     *
     * @return bool
     */
    public function administration(): bool
    {
        return in_array($this, [self::UserCreated, self::PasswordChanged], true);
    }

    /**
     * Identify customer billing events delivered at organisation level.
     *
     * @return bool
     */
    public function billing(): bool
    {
        return str_starts_with($this->value, 'billing.');
    }

    /**
     * Return site and environment events suitable for an organisation or site subscription.
     *
     * @return array<self>
     */
    public static function environments(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type) => ! $type->administration() && ! $type->billing()));
    }

    /**
     * Return every event operators can subscribe to across Aeris.
     *
     * @return array<self>
     */
    public static function operator(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type) => ! $type->billing()));
    }

    /**
     * Return customer billing events.
     *
     * @return array<self>
     */
    public static function billingEvents(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type) => $type->billing()));
    }
}
