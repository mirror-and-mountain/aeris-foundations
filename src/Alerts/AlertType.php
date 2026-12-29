<?php

namespace MM\Aeris\Alerts;

use MM\Aeris\CustomerPortal\ServiceTypes\WebHosting;
use MM\Aeris\Features\Features;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;

enum AlertType: string
{
    case UserCreated = 'user.created';
    case PasswordChanged = 'user.password_changed';
    case CustomerRegistered = 'customer.registered';
    case OrganizationUserCreated = 'organization.user_created';
    case EnvironmentCreated = 'environment.created';
    case EnvironmentDeleted = 'environment.deleted';
    case ProvisioningSucceeded = 'provisioning.succeeded';
    case ProvisioningFailed = 'provisioning.failed';
    case StartSucceeded = 'start.succeeded';
    case StartFailed = 'start.failed';
    case StopSucceeded = 'stop.succeeded';
    case StopFailed = 'stop.failed';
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
    case BillingSubscriptionCreated = 'billing.subscription_created';
    case BillingSubscriptionEnding = 'billing.subscription_ending';
    case BillingSubscriptionCancelled = 'billing.subscription_cancelled';
    case InfrastructureQueued = 'infrastructure.queued';
    case InfrastructureFailed = 'infrastructure.failed';
    case InfrastructureSucceeded = 'infrastructure.succeeded';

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
     * Group the event for preference screens and recipient rules.
     *
     * @return AlertCategory
     */
    public function category(): AlertCategory
    {
        return match ($this) {
            self::UserCreated, self::PasswordChanged => AlertCategory::Users,
            self::CustomerRegistered => AlertCategory::Customers,
            self::OrganizationUserCreated => AlertCategory::Organization,
            self::EnvironmentCreated, self::EnvironmentDeleted, self::ProvisioningSucceeded, self::ProvisioningFailed => AlertCategory::Environments,
            self::EnvironmentDown, self::EnvironmentRecovered => AlertCategory::Availability,
            self::BillingSubscriptionCreated, self::BillingSubscriptionEnding, self::BillingSubscriptionCancelled => AlertCategory::Billing,
            self::InfrastructureQueued, self::InfrastructureFailed, self::InfrastructureSucceeded => AlertCategory::Infrastructure,
            default => AlertCategory::Operations,
        };
    }

    /**
     * Identify account events restricted to super administrators.
     *
     * @return bool
     */
    public function administration(): bool
    {
        return $this->category() === AlertCategory::Users;
    }

    /**
     * Identify billing events, which Aeris sends only to required recipients.
     *
     * @return bool
     */
    public function billing(): bool
    {
        return $this->category() === AlertCategory::Billing;
    }

    /**
     * Identify failures that need operator attention.
     *
     * @return bool
     */
    public function failure(): bool
    {
        return str_ends_with($this->value, '.failed');
    }

    /**
     * Whether Aeris always emails the portal-wide operator recipients about this event.
     *
     * @return bool
     */
    public function operatorRequired(): bool
    {
        return $this->failure() || $this->billing() || $this->category() === AlertCategory::Infrastructure
            || in_array($this, [self::EnvironmentDown, self::EnvironmentRecovered], true);
    }

    /**
     * Whether Aeris always emails the organisation's billing contact about this event.
     *
     * @return bool
     */
    public function customerRequired(): bool
    {
        return $this === self::BillingSubscriptionEnding;
    }

    /**
     * Return opt-in events for the portal-wide operator recipients.
     *
     * @return array<self>
     */
    public static function portalOptional(): array
    {
        $types = [self::UserCreated, self::PasswordChanged, self::CustomerRegistered, self::EnvironmentCreated];

        return self::available(PortalSetting::current()->customer_portals_enabled
            ? $types : array_filter($types, fn (self $type) => $type !== self::CustomerRegistered));
    }

    /**
     * Return events always sent to the portal-wide operator recipients.
     *
     * @return array<self>
     */
    public static function portalRequired(): array
    {
        return self::available(array_filter(self::cases(), fn (self $type) => $type->operatorRequired()));
    }

    /**
     * Return site and environment events suitable for an organisation or site subscription.
     *
     * @return array<self>
     */
    public static function environments(): array
    {
        return self::available(array_filter(self::cases(), fn (self $type) => $type->category()->site()));
    }

    /**
     * Return site events for organisation and site scopes, available only while the Web Hosting service is enabled.
     *
     * @return array<self>
     */
    public static function organizationEnvironments(): array
    {
        return isset(app(Features::class)->serviceTypes()[WebHosting::ID]) ? self::environments() : [];
    }

    /**
     * Keep only events whose category can currently be shown, hiding site categories without Web Hosting.
     *
     * @param  array<self>  $types  Candidate events.
     * @return array<self>
     */
    private static function available(array $types): array
    {
        return array_values(array_filter($types, fn (self $type) => $type->category()->available()));
    }

    /**
     * Return events customers can subscribe to for a whole organisation.
     *
     * @return array<self>
     */
    public static function customerOrganization(): array
    {
        return [self::OrganizationUserCreated, ...self::organizationEnvironments()];
    }

    /**
     * Group events by category, preserving category and event order.
     *
     * @param  array<self>  $types  Events to group.
     * @return array<string, array{category: AlertCategory, types: array<self>}>
     */
    public static function byCategory(array $types): array
    {
        $groups = [];
        foreach (AlertCategory::cases() as $category) {
            $matching = array_values(array_filter($types, fn (self $type) => $type->category() === $category));
            if ($matching !== []) {
                $groups[$category->value] = ['category' => $category, 'types' => $matching];
            }
        }

        return $groups;
    }
}
