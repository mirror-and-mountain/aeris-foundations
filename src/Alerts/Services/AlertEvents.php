<?php

namespace MM\Aeris\Alerts\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Alerts\AlertCategory;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Mail\AlertMessage;
use MM\Aeris\Alerts\Models\AlertDelivery;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\Alerts\Models\AlertSubscription;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\CustomerPortal\Models\CustomerAlertSubscription;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use MM\Aeris\CustomerPortal\Services\CustomerAlertSubscriptions;
use MM\Aeris\CustomerPortal\Services\CustomerBillingAlerts;
use MM\Aeris\CustomerPortal\Services\CustomerFailureLog;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\MailLog;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Support\Models;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\WorkerPools;
use Throwable;

class AlertEvents
{
    /**
     * Observe durable transitions shared by browser, API and background operations.
     *
     * @return void
     */
    public static function observe(): void
    {
        Models::user()::created(fn (User $user) => app(self::class)->account($user, AlertType::UserCreated, 'user:'.$user->id));
        PortalUser::created(function (PortalUser $user): void {
            if (PortalSetting::current()->customer_portals_enabled) {
                app(self::class)->record(AlertType::CustomerRegistered, 'customer:'.$user->id, null,
                    ['account' => $user->name, 'account_email' => $user->email]);
            }
        });
        PortalMembership::created(function (PortalMembership $membership): void {
            $user = $membership->user;
            if ($user !== null) {
                app(self::class)->record(AlertType::OrganizationUserCreated, 'membership:'.$membership->id, $membership->organization_id,
                    ['account' => $user->name, 'account_email' => $user->email, 'organization' => $membership->organization?->name]);
            }
        });
        SiteEnvironment::created(fn (SiteEnvironment $environment) => app(self::class)->environment($environment, AlertType::EnvironmentCreated, 'created'));
        SiteEnvironment::deleted(fn (SiteEnvironment $environment) => app(self::class)->environment($environment, AlertType::EnvironmentDeleted, 'deleted'));
        SiteEnvironment::updated(function (SiteEnvironment $environment): void {
            if ($environment->wasChanged('status') && ($environment->getOriginal('status') === 'provisioning'
                || ! $environment->getOriginal('worker_claim_confirmed'))) {
                $type = match (true) {
                    $environment->status === 'ready' && $environment->worker_claim_confirmed && $environment->error === null => AlertType::ProvisioningSucceeded,
                    $environment->status === 'failed' => AlertType::ProvisioningFailed,
                    default => null,
                };
                if ($type !== null) {
                    app(self::class)->environment($environment, $type, $type->value.':'.$environment->status_revision);
                }
            }
        });
        ServiceSubscription::saved(function (ServiceSubscription $subscription): void {
            $scheduled = $subscription->wasRecentlyCreated ? $subscription->cancellation_requested_at !== null
                : $subscription->wasChanged('cancellation_requested_at') && $subscription->getOriginal('cancellation_requested_at') === null;
            if ($scheduled) {
                try {
                    app(CustomerBillingAlerts::class)->cancellationScheduled($subscription);
                } catch (Throwable $exception) {
                    CustomerFailureLog::record('billing.alerts', $exception);
                }
            }
        });
        foreach ([SiteBackup::class, SiteSyncRun::class, SiteRecovery::class] as $class) {
            $class::updated(function (Model $operation): void {
                if ($operation->wasChanged('state')) {
                    app(self::class)->operation($operation);
                }
            });
        }
    }

    /**
     * Record account events without passwords, hashes, session data or MFA secrets.
     *
     * @param  User  $user  Affected account.
     * @param  AlertType  $type  Account event.
     * @param  string|null  $key  Stable creation key or a fresh password-change identifier.
     * @return void
     */
    public function account(User $user, AlertType $type, ?string $key = null): void
    {
        $this->record($type, $key ?? (string) Str::uuid(), null, ['account' => $user->name, 'account_email' => $user->email]);
    }

    /**
     * Snapshot an environment before its related records can be removed.
     *
     * @param  SiteEnvironment  $environment  Source environment.
     * @param  AlertType  $type  Lifecycle or availability event.
     * @param  string  $key  Transition identity within the environment.
     * @param  array<string, mixed>  $details  Safe additional event metadata.
     * @return void
     */
    public function environment(SiteEnvironment $environment, AlertType $type, string $key, array $details = []): void
    {
        $site = $environment->site()->firstOrFail();
        $this->record($type, 'environment:'.$environment->id.':'.$key, $site->organization_id,
            ['site_id' => $site->id, 'site' => $site->title, 'environment_id' => $environment->id, 'environment' => $environment->name,
                'worker_id' => $environment->worker_connection_id] + $details);
    }

    /**
     * Record explicit start/stop outcomes without treating status polling as an operation.
     *
     * @param  SiteEnvironment  $environment  Operated environment.
     * @param  string  $action  Start, stop or remove; container removal has no start/stop subscription.
     * @param  bool  $succeeded  Whether the requested result was confirmed.
     * @param  string  $key  Stable action revision or local request UUID.
     * @return void
     */
    public function lifecycle(SiteEnvironment $environment, string $action, bool $succeeded, string $key): void
    {
        $type = match ($action) {
            'start' => $succeeded ? AlertType::StartSucceeded : AlertType::StartFailed,
            'stop' => $succeeded ? AlertType::StopSucceeded : AlertType::StopFailed,
            default => null,
        };
        if ($type !== null) {
            $this->environment($environment, $type, 'lifecycle:'.$action.':'.$key);
        }
    }

    /**
     * Record a subscription billing event for the required operator and billing-contact recipients.
     *
     * @param  string  $organizationId  Billed organisation.
     * @param  AlertType  $type  Billing event.
     * @param  string  $key  Stable Stripe object identity for this transition.
     * @param  array<string, mixed>  $details  Non-secret billing summary shown in the email.
     * @return void
     */
    public function billing(string $organizationId, AlertType $type, string $key, array $details = []): void
    {
        if (! $type->billing()) {
            return;
        }
        $this->record($type, 'billing:'.$organizationId.':'.$key, $organizationId,
            ['organization' => Models::organization()::whereKey($organizationId)->value('name')] + $details);
    }

    /**
     * Record a worker pool machine provisioning transition once per run; alert failures never interrupt provisioning.
     *
     * @param  string  $runId  Infrastructure run UUID.
     * @param  AlertType  $type  Queued, failed or succeeded infrastructure event.
     * @return void
     */
    public function infrastructure(string $runId, AlertType $type): void
    {
        try {
            $run = DB::table('infrastructure_runs')->where('id', $runId)->first();
            if ($run === null || $run->operation !== 'provision' || $type->category() !== AlertCategory::Infrastructure) {
                return;
            }
            $this->record($type, 'infrastructure:'.$run->id, null, [
                'pool_id' => $run->worker_pool_id, 'pool' => WorkerPool::whereKey($run->worker_pool_id)->value('name'),
                'address' => explode('/', (string) $run->private_address, 2)[0], 'run_id' => $run->id,
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Report success once a recently provisioned pool worker is installed, online and routable.
     *
     * @param  WorkerConnection  $worker  Freshly observed worker.
     * @return void
     */
    public function workerProvisioned(WorkerConnection $worker): void
    {
        if ($worker->worker_pool_id === null) {
            return;
        }
        $run = DB::table('infrastructure_runs')->where('worker_connection_id', $worker->id)->where('operation', 'provision')
            ->where('bundle_state', 'consumed')->whereNull('operator_failed_at')->where('created_at', '>', now()->subDay())->value('id');
        if ($run === null || AlertDelivery::where('event_key', hash('sha256', AlertType::InfrastructureSucceeded->value.':infrastructure:'.$run))->exists()
            || ! app(WorkerPools::class)->ready($worker)) {
            return;
        }
        $this->infrastructure($run, AlertType::InfrastructureSucceeded);
    }

    /**
     * Emit completion/error alerts once, ignoring polling and intermediate phase changes.
     *
     * @param  Model  $operation  Backup, sync or recovery record.
     * @return void
     */
    public function operation(Model $operation): void
    {
        $outcome = match ($operation->state) {
            'ready', 'succeeded' => 'succeeded',
            'failed', 'unknown' => 'failed',
            default => null,
        };
        $kind = match (true) {
            $operation instanceof SiteBackup => 'backup',
            $operation instanceof SiteSyncRun => 'sync',
            $operation instanceof SiteRecovery => $operation->kind,
        };
        if ($kind === 'fresh' && $outcome === 'failed') {
            $kind = 'provisioning';
        }
        $type = $outcome === null ? null : AlertType::tryFrom($kind.'.'.$outcome);
        if ($type === null) {
            return;
        }
        $site = Site::find($operation->site_id);
        $organizationId = $operation instanceof SiteBackup ? $operation->organization_id : $site?->organization_id;
        if ($site === null && ! $operation instanceof SiteBackup) {
            return;
        }
        $this->record($type, $kind.':'.$operation->getKey().':'.$outcome.':'.($operation->operation_generation ?? 0),
            $organizationId, ['site_id' => $site?->id, 'site' => $site?->title ?? $operation->site_slug,
                'environment' => match (true) {
                    $operation instanceof SiteBackup => $operation->environment,
                    $operation instanceof SiteSyncRun => $operation->destination,
                    $operation instanceof SiteRecovery => implode(', ', array_column($operation->environments ?? [], 'name')),
                },
                'operation_id' => $operation->getKey(), 'state' => $operation->state]);
    }

    /**
     * Atomically fan out to recipient groups, required recipients and legacy subscribers, sending each address once.
     *
     * @param  AlertType  $type  Event to deliver.
     * @param  string  $key  Stable transition identity.
     * @param  string|null  $organizationId  Owning organisation, or null for local/account events.
     * @param  array<string, mixed>  $context  Non-secret event snapshot.
     * @return void
     */
    private function record(AlertType $type, string $key, ?string $organizationId, array $context): void
    {
        DB::transaction(function () use ($type, $key, $organizationId, $context): void {
            $eventKey = hash('sha256', $type->value.':'.$key);
            $siteId = isset($context['site_id']) ? $context['site_id'] : null;
            $groups = app(AlertRecipientGroups::class);
            $targets = [];
            foreach (AlertRecipientGroup::whereJsonContains('events', $type->value)->get() as $group) {
                if ($groups->allows($group, $type, $organizationId, $siteId)) {
                    foreach ($group->recipients as $recipient) {
                        $targets[$group->audience.':'.$recipient] = [$group->audience, $recipient];
                    }
                }
            }
            foreach ($type->operatorRequired() ? $groups->operatorRequiredRecipients() : [] as $recipient) {
                $targets['operator:'.$recipient] = ['operator', $recipient];
            }
            foreach ($type->customerRequired() ? $groups->customerRequiredRecipients($organizationId) : [] as $recipient) {
                $targets['customer:'.$recipient] = ['customer', $recipient];
            }
            foreach ($targets as [$audience, $recipient]) {
                $delivery = AlertDelivery::firstOrCreate([
                    'delivery_key' => hash('sha256', $eventKey.':'.$audience.':'.$recipient),
                ], [
                    'event_key' => $eventKey, 'audience' => $audience, 'organization_id' => $organizationId,
                    'type' => $type->value, 'recipient' => $recipient,
                    'context' => $context + ['occurred_at' => now()->toIso8601String()], 'next_attempt_at' => now(),
                ]);
                if ($delivery->wasRecentlyCreated) {
                    DB::afterCommit(fn () => MailLog::record('queued', [$delivery->recipient], $delivery->id,
                        (new AlertMessage($delivery))->envelope()->subject));
                }
            }
            $subscriptions = AlertSubscription::with('user')->whereJsonContains('events', $type->value)
                ->where(fn ($query) => $query->whereNull('organization_id')->when($organizationId !== null,
                    fn ($query) => $query->orWhere('organization_id', $organizationId)))->get()->unique('user_id');
            foreach ($subscriptions as $subscription) {
                $user = $subscription->user;
                if ($user === null || isset($targets['operator:'.mb_strtolower($user->email)])
                    || ! app(AlertSubscriptions::class)->wants($user, $type, $organizationId)) {
                    continue;
                }
                $delivery = AlertDelivery::firstOrCreate(['user_id' => $user->id, 'event_key' => hash('sha256', $type->value.':'.$key)],
                    ['organization_id' => $organizationId, 'type' => $type->value, 'recipient' => $user->email,
                        'context' => $context + ['occurred_at' => now()->toIso8601String()], 'next_attempt_at' => now()]);
                if ($delivery->wasRecentlyCreated) {
                    DB::afterCommit(fn () => MailLog::record('queued', [$delivery->recipient], $delivery->id,
                        (new AlertMessage($delivery))->envelope()->subject));
                }
            }
            if ($organizationId === null || $type->administration() || $type->billing() || empty($context['site_id'])) {
                return;
            }
            $siteId = $context['site_id'];
            $customerSubscriptions = CustomerAlertSubscription::with('membership.user')
                ->whereJsonContains('events', $type->value)
                ->whereHas('membership', fn ($query) => $query->where('organization_id', $organizationId))
                ->whereHas('sites', fn ($query) => $query->where('sites.id', $siteId))->get();
            foreach ($customerSubscriptions as $subscription) {
                $customer = $subscription->membership?->user;
                if ($customer === null || isset($targets['customer:'.mb_strtolower($customer->email)])
                    || ! app(CustomerAlertSubscriptions::class)->wants($customer, $type, $organizationId, $siteId)) {
                    continue;
                }
                $delivery = AlertDelivery::firstOrCreate(['portal_user_id' => $customer->id, 'event_key' => hash('sha256', $type->value.':'.$key)],
                    ['organization_id' => $organizationId, 'type' => $type->value, 'recipient' => $customer->email,
                        'context' => $context + ['occurred_at' => now()->toIso8601String()], 'next_attempt_at' => now()]);
                if ($delivery->wasRecentlyCreated) {
                    DB::afterCommit(fn () => MailLog::record('queued', [$delivery->recipient], $delivery->id,
                        (new AlertMessage($delivery))->envelope()->subject));
                }
            }
        });
    }
}
