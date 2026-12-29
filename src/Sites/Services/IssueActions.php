<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;

/**
 * The single definition of which resolution actions exist, who may use them and when they apply.
 *
 * Panels render the descriptors returned here and controllers call authorize() with the same keys,
 * so a button is shown exactly when its request would be accepted.
 */
class IssueActions
{
    /** Actions only a SuperAdmin may take. */
    private const SUPER_ADMIN = ['site.stop', 'emergency.check', 'emergency.retry', 'emergency.release', 'backup.cancel-transfer', 'route.retry'];

    /** Actions customers may take when they manage the site. */
    private const CUSTOMER = ['environment.check', 'environment.retry', 'environment.ssh', 'environment.address', 'sync.check', 'sync.resume'];

    /**
     * Create the registry for one actor.
     *
     * @param  bool  $manage  Whether the actor may manage the site.
     * @param  bool  $superAdmin  Whether the actor is a SuperAdmin.
     * @param  bool  $customer  Whether the actor uses the customer portal.
     * @return void
     */
    public function __construct(private readonly bool $manage, private readonly bool $superAdmin = false, private readonly bool $customer = false) {}

    /**
     * Build the registry for a portal operator.
     *
     * @param  User|null  $user  Signed-in operator.
     * @return self Registry.
     */
    public static function forOperator(?User $user): self
    {
        return new self(in_array($user?->role, [PortalRole::SuperAdmin, PortalRole::OrganizationManager], true),
            $user?->role === PortalRole::SuperAdmin);
    }

    /**
     * Build the registry for a customer portal member.
     *
     * @param  bool  $manage  Whether the member manages the site.
     * @return self Registry.
     */
    public static function forCustomer(bool $manage): self
    {
        return new self($manage, customer: true);
    }

    /**
     * Build the registry for the actor making a request; customer routes are already scoped to managers.
     *
     * @param  Request  $request  Incoming request.
     * @return self Registry.
     */
    public static function forRequest(Request $request): self
    {
        $user = $request->user('web');

        return $request->routeIs('customer.*') || ! $user instanceof User ? self::forCustomer(true) : self::forOperator($user);
    }

    /**
     * Report whether the actor's role allows an action at all.
     *
     * @param  string  $action  Action key.
     * @return bool Whether the role permits it.
     */
    public function permitted(string $action): bool
    {
        if (in_array($action, self::SUPER_ADMIN, true)) {
            return $this->superAdmin && ! $this->customer;
        }

        return $this->manage && (! $this->customer || in_array($action, self::CUSTOMER, true));
    }

    /**
     * Report whether an action applies to the site and operation in their current state.
     *
     * @param  string  $action  Action key.
     * @param  Site  $site  Owning site.
     * @param  Model|null  $subject  Environment or operation the action targets.
     * @return bool Whether the action applies.
     */
    public static function ready(string $action, Site $site, ?Model $subject = null): bool
    {
        $stopped = $site->emergency_stop_requested_at !== null;
        $state = $subject?->getAttribute('state');

        return match ($action) {
            'site.stop' => ! $stopped,
            'emergency.check', 'emergency.retry', 'emergency.release' => $stopped,
            'environment.check' => $subject instanceof SiteEnvironment && ! EnvironmentIssues::managed($subject->worker_action_pending),
            'environment.force' => $subject instanceof SiteEnvironment && ! EnvironmentIssues::managed($subject->worker_action_pending),
            'environment.reservation' => true,
            'environment.retry' => $subject instanceof SiteEnvironment && EnvironmentIssues::retryable($subject, 'rejected') === 'start',
            'environment.ssh' => $subject instanceof SiteEnvironment && EnvironmentIssues::retryable($subject, 'ssh') === 'ssh',
            'environment.address' => $subject instanceof SiteEnvironment && $subject->worker_action_pending === 'address' && $subject->pending_url !== null,
            'route.retry' => $subject instanceof CloudflareRoute && $state === 'error',
            'backup.cancel-transfer' => $subject instanceof SiteBackup && in_array($state, ['queued', 'running', 'transferring', 'unknown'], true),
            'recovery.pause' => $subject instanceof SiteRecovery && in_array($state, ['queued', 'running'], true)
                && ($subject->error || $subject->kind === 'fresh'),
            'recovery.resume' => $subject instanceof SiteRecovery && ! $stopped && $state === 'unknown',
            'recovery.routing' => $subject instanceof SiteRecovery && ! $stopped && $subject->kind === 'migration' && $state === 'running'
                && $subject->phase === 'awaiting_routing',
            'recovery.release' => $subject instanceof SiteRecovery && ! $stopped && in_array($state, ['unknown', 'failed'], true)
                && ! ($subject->routing['local_cleanup_complete'] ?? false)
                && ! (isset($subject->routing['address_mode']) && ($subject->routing['complete'] ?? false)),
            'sync.check' => $subject instanceof SiteSyncRun && in_array($state, ['queued', 'running', 'unknown'], true),
            'sync.resume' => $subject instanceof SiteSyncRun && $subject->selection !== null && $state === 'unknown',
            'sync.release' => $subject instanceof SiteSyncRun && $subject->selection !== null && in_array($state, ['failed', 'unknown'], true),
            'runtime.submit' => $subject instanceof RuntimeUpgradeRun && ! $stopped && $state === 'reserved',
            'runtime.cancel' => $subject instanceof RuntimeUpgradeRun && ! $stopped && in_array($state, ['reserved', 'cancelled'], true),
            'runtime.check' => $subject instanceof RuntimeUpgradeRun && in_array($state, ['submitted', 'queued', 'running', 'unknown', 'failed', 'settled'], true),
            'runtime.retry' => $subject instanceof RuntimeUpgradeRun && ! $stopped && in_array($state, ['submitted', 'unknown'], true),
            'runtime.recover' => $subject instanceof RuntimeUpgradeRun && ! $stopped && $state === 'failed',
            default => false,
        };
    }

    /**
     * Report whether the actor may take an action now.
     *
     * @param  string  $action  Action key.
     * @param  Site  $site  Owning site.
     * @param  Model|null  $subject  Environment or operation the action targets.
     * @return bool Whether the action is available.
     */
    public function allows(string $action, Site $site, ?Model $subject = null): bool
    {
        return $this->permitted($action) && self::ready($action, $site, $subject);
    }

    /**
     * Reject a request the panel would not have offered: 403 for the role, 409 for the current state.
     *
     * Call with the locked site and operation so the check cannot race another request.
     *
     * @param  string  $action  Action key.
     * @param  Site  $site  Locked owning site.
     * @param  Model|null  $subject  Locked environment or operation.
     * @return void
     */
    public function authorize(string $action, Site $site, ?Model $subject = null): void
    {
        abort_unless($this->permitted($action), 403);
        abort_unless(self::ready($action, $site, $subject), 409, Copy::text('pages.shared.issues.outcomes.changed'));
    }

    /**
     * List the actions an operator can take on one issue in the Needs attention panel.
     *
     * @param  array<string, mixed>  $issue  Issue from EnvironmentIssues::forSite().
     * @param  Site  $site  Owning site.
     * @param  int|null  $forceEnvironment  Environment whose last check offered a forced release.
     * @param  int  $unprovenConsumers  Queue consumers the last emergency release could not prove stopped.
     * @return array<int, array<string, mixed>> Descriptors with key, label, icon, url, fields, href, danger, confirm and partial.
     */
    public function forIssue(array $issue, Site $site, ?int $forceEnvironment = null, int $unprovenConsumers = 0): array
    {
        if ($this->customer) {
            return $this->forCustomerIssue($issue, $site);
        }
        $subject = $issue['subject'] ?? null;
        $site_ = ['organization' => $site->organization_id, 'site' => $site->id];
        $environment = $issue['environment'] ? $site_ + ['environment' => $issue['environment']->id] : null;
        $actions = [];
        $add = function (string $key, array $descriptor) use (&$actions, $site, $subject): void {
            if ($this->allows($key, $site, $descriptor['subject'] ?? $subject)) {
                unset($descriptor['subject']);
                $actions[] = $descriptor + ['key' => $key, 'fields' => [], 'href' => null, 'url' => null, 'danger' => false, 'confirm' => null, 'partial' => null];
            }
        };
        $text = fn (string $key, array $values = []) => Copy::text($key, $values);
        switch ($issue['kind']) {
            case 'emergency':
                $add('emergency.check', ['label' => $text('pages.shared.issues.emergency.check'), 'icon' => 'refresh',
                    'url' => route('organizations.sites.emergency-stop.check', $site_)]);
                $add('emergency.retry', ['label' => $text('pages.shared.issues.emergency.retry'), 'icon' => 'stop',
                    'url' => route('organizations.sites.emergency-stop.retry', $site_)]);
                $add('emergency.release', ['label' => $text('pages.shared.issues.actions.release'), 'icon' => 'start',
                    'url' => route('organizations.sites.emergency-stop.release', $site_),
                    'partial' => $unprovenConsumers > 0 ? ['view' => 'aeris::sites.partials.queue-attestation',
                        'data' => ['attestRoute' => route('organizations.sites.emergency-stop.release', $site_)]] : null]);
                break;
            case 'recovery':
                $add('recovery.pause', ['label' => $text('pages.sites.show.recovery-status.'.($subject?->kind === 'fresh' ? 'pause-preparation' : 'pause-retries')),
                    'icon' => 'stop', 'url' => route('organizations.sites.recoveries.pause', $site_ + ['recovery' => $subject?->id])]);
                $add('recovery.resume', ['label' => $text('pages.sites.show.recovery-status.resume-after-inspection'), 'icon' => 'start',
                    'url' => route('organizations.sites.recoveries.resume', $site_ + ['recovery' => $subject?->id]), 'fields' => ['confirmation' => 'inspect'],
                    'confirm' => ['title' => $text('pages.sites.show.recovery-status.resume-this-operation'),
                        'body' => $text('pages.sites.show.recovery-status.first-stop-and-inspect-the-original-requests-and-jobs-worker-data-and-ro'),
                        'submit' => $text('pages.sites.show.recovery-status.confirm')]]);
                $add('recovery.release', ['label' => $text('pages.sites.show.recovery-status.release-after-inspection'), 'icon' => 'delete', 'danger' => true,
                    'url' => route('organizations.sites.recoveries.release', $site_ + ['recovery' => $subject?->id]), 'fields' => ['confirmation' => 'release'],
                    'confirm' => ['title' => $text('pages.sites.show.recovery-status.release-this-operation'),
                        'body' => $text('pages.sites.show.recovery-status.stop-related-requests-and-jobs-first-inspect-site-data-and-restore-the-o'),
                        'checkbox' => ['name' => 'inspected', 'label' => $text('pages.sites.show.recovery-status.i-stopped-related-work-and-checked-site-data-and-routing')],
                        'submit' => $text('pages.sites.show.recovery-status.release-operation')]]);
                break;
            case 'sync':
                $add('sync.check', ['label' => $text('pages.sites.environments.sync.check-sync-status'), 'icon' => 'refresh',
                    'url' => route('organizations.sites.environments.sync.reconcile', $site_ + ['run' => $subject?->id])]);
                $add('sync.resume', ['label' => $text('pages.sites.environments.sync.resume-monitoring'), 'icon' => 'start',
                    'url' => route('organizations.sites.environments.sync.reconcile', $site_ + ['run' => $subject?->id]), 'fields' => ['resume_monitoring' => '1']]);
                $add('sync.release', ['label' => $text('pages.sites.environments.sync.release-after-inspection'), 'icon' => 'delete', 'danger' => true,
                    'url' => route('organizations.sites.environments.sync.release', $site_ + ['run' => $subject?->id]),
                    'confirm' => ['title' => $text('pages.sites.environments.sync.release-synchronization'),
                        'body' => $text('pages.sites.environments.sync.inspect-destination-files-and-database-first-this-settles-the-original-o'),
                        'checkbox' => ['name' => 'inspected', 'label' => $text('pages.sites.environments.sync.i-inspected-the-worker-and-destination-and-confirmed-all-related-work-ha')],
                        'typed' => ['label' => $text('pages.sites.environments.sync.type-value', ['value' => $site->slug])],
                        'submit' => $text('pages.sites.environments.sync.release-operation')]]);
                break;
            case 'runtime':
                $runtime = $subject ? $site_ + ['environment' => $subject->site_environment_id, 'run' => $subject->id] : $site_;
                foreach (['check' => 'refresh', 'retry' => 'restore', 'cancel' => 'stop'] as $verb => $icon) {
                    $add('runtime.'.$verb, ['label' => $text('pages.environment-runtime.'.$verb), 'icon' => $icon,
                        'url' => $subject ? route('organizations.sites.environments.runtime.'.$verb, $runtime) : null]);
                }
                $add('runtime.recover', ['label' => $text('pages.environment-runtime.recover'), 'icon' => 'restore', 'danger' => true,
                    'url' => $subject ? route('organizations.sites.environments.runtime.recover', $runtime) : null,
                    'confirm' => ['title' => $text('pages.environment-runtime.recovery-title'), 'body' => $text('pages.environment-runtime.recovery-warning'),
                        'checkbox' => ['name' => 'confirmed', 'label' => $text('pages.environment-runtime.recovery-approve')],
                        'typed' => ['label' => $text('pages.environment-runtime.confirm').': '.$subject?->worker_site_slug],
                        'submit' => $text('pages.environment-runtime.recover')]]);
                break;
            case 'route':
                $add('route.retry', ['label' => $text('pages.shared.issues.actions.retry'), 'icon' => 'restore',
                    'url' => route('integrations.cloudflare.routes.retry', $subject)]);
                if ($actions === [] && $issue['target']) {
                    $issue['action'] = 'link';
                }
                break;
            case 'backup':
                if ($issue['action'] !== 'cancel-transfer') {
                    break;
                }
                $add('backup.cancel-transfer', ['label' => $text('pages.shared.issues.actions.cancel-transfer'), 'icon' => 'stop',
                    'partial' => ['view' => 'aeris::backups.cancel-transfer', 'data' => ['cancelTransferRoute' => 'organizations.sites.backups.cancel-transfer',
                        'cancelTransferParameters' => $site_, 'cancelBackupId' => $subject?->id, 'cancelSiteSlug' => $site->slug]]]);
                break;
            default:
                if ($issue['retry'] === 'start' && $environment) {
                    $add('environment.retry', ['label' => $text('pages.shared.issues.actions.retry'), 'icon' => 'restore',
                        'url' => route('organizations.sites.environments.lifecycle', $environment), 'fields' => ['action' => 'start']]);
                }
                if ($issue['action'] === 'check' && $environment) {
                    $add('environment.check', ['label' => $text('pages.shared.issues.actions.check'), 'icon' => 'refresh',
                        'url' => route('organizations.sites.environments.recover', $environment)]);
                    if ($forceEnvironment === $issue['environment']->id) {
                        $deletion = (bool) $issue['environment']->worker_deletion_pending;
                        $add('environment.force', ['label' => $text('pages.shared.issues.actions.'.($deletion ? 'forget' : 'force')), 'icon' => 'start', 'danger' => true,
                            'url' => route('organizations.sites.environments.recover', $environment), 'fields' => ['force' => '1'],
                            'confirm' => ['title' => $text('pages.shared.issues.force.'.($deletion ? 'forget-title' : 'title')),
                                'body' => $text('pages.shared.issues.force.'.($deletion ? 'forget-body' : 'body')),
                                'checkbox' => ['name' => 'inspected', 'label' => $text('pages.shared.issues.force.inspected')],
                                'typed' => ['label' => $text('pages.shared.issues.force.confirm', ['slug' => $issue['environment']->worker_site_slug])],
                                'submit' => $text('pages.shared.issues.force.'.($deletion ? 'forget-submit' : 'submit'))]]);
                    }
                } elseif ($issue['action'] === 'reservation') {
                    $add('environment.reservation', ['label' => $text('pages.shared.issues.actions.reservation'), 'icon' => 'delete', 'danger' => true,
                        'url' => route('organizations.sites.release-reservation', $site_),
                        'confirm' => ['title' => $text('pages.shared.issues.actions.reservation'),
                            'body' => $text('pages.sites.show.environment-card.inspect-the-worker-site-data-and-dns-first-stop-the-original-request-and'),
                            'checkbox' => ['name' => 'inspected', 'label' => $text('pages.sites.show.environment-card.i-inspected-the-worker-and-dns-and-confirmed-all-related-work-has-stoppe')],
                            'typed' => ['label' => $text('pages.sites.show.environment-card.type-value-to-release-this-reservation', ['value' => $site->slug])],
                            'submit' => $text('pages.sites.show.environment-card.release-reservation-only')]]);
                } elseif ($issue['action'] === 'address' && $environment) {
                    $add('environment.address', ['label' => $text('pages.shared.issues.actions.address'), 'icon' => 'refresh',
                        'url' => route('organizations.sites.environments.address.reconcile', $environment)]);
                }
        }
        if (in_array($issue['action'], ['link', 'cancel-transfer'], true) && $issue['target']) {
            $actions[] = ['key' => 'link', 'label' => $text('pages.shared.issues.actions.link'), 'icon' => 'information',
                'href' => str_starts_with($issue['target'], '#') ? $issue['target'] : '#backups', 'url' => null, 'fields' => [],
                'danger' => false, 'confirm' => null, 'partial' => null];
        }

        return $actions;
    }

    /**
     * List the safe actions a customer can take on one issue; everything else is left to the operator team.
     *
     * @param  array<string, mixed>  $issue  Customer issue from EnvironmentIssues::forSite().
     * @param  Site  $site  Owning site.
     * @return array<int, array<string, mixed>> Descriptors in the forIssue() shape.
     */
    private function forCustomerIssue(array $issue, Site $site): array
    {
        $environment = $issue['environment'];
        if (! $environment instanceof SiteEnvironment) {
            return [];
        }
        $parameters = [$site->organization_id, $site->id, $environment->id];
        $candidates = [
            'environment.retry' => $issue['retry'] === 'start' ? ['retry', 'restore', 'customer.sites.environments.retry'] : null,
            'environment.ssh' => $issue['retry'] === 'ssh' ? ['retry', 'restore', 'customer.sites.environments.retry'] : null,
            'environment.check' => $issue['action'] === 'check' ? ['check-customer', 'refresh', 'customer.sites.environments.check'] : null,
        ];
        $actions = [];
        foreach (array_filter($candidates) as $key => [$label, $icon, $route]) {
            if ($this->allows($key, $site, $environment)) {
                $actions[] = ['key' => $key, 'label' => Copy::text('pages.shared.issues.actions.'.$label), 'icon' => $icon,
                    'url' => route($route, $parameters), 'fields' => [], 'href' => null, 'danger' => false, 'confirm' => null, 'partial' => null];
            }
        }

        return $actions;
    }
}
