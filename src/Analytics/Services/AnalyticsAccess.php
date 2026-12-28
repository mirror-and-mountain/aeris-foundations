<?php

namespace MM\Aeris\Analytics\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use MM\Aeris\Analytics\Models\AnalyticsAccount;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Umami\Services\Umami;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Users\Models\User;

class AnalyticsAccess
{
    public const NONE = 'none';

    public const READ = 'read';

    public const WRITE = 'write';

    public const ADMIN = 'admin';

    public const LEVELS = [self::NONE, self::READ, self::WRITE];

    /**
     * Create the analytics access policy.
     *
     * @param  Umami  $umami  Umami connection.
     * @param  CustomerAccess  $customers  Customer site boundary.
     * @return void
     */
    public function __construct(private Umami $umami, private CustomerAccess $customers) {}

    /**
     * Decide whether a site's plan includes analytics; operator-created sites always do.
     *
     * @param  Site  $site  Logical site.
     * @return bool
     */
    public function entitled(Site $site): bool
    {
        $request = $site->customerRequest;
        if ($request === null) {
            return true;
        }
        if ($request->plan !== null) {
            return (bool) $request->plan->includes_analytics;
        }

        return ($request->plan_snapshot['includes_analytics'] ?? false) === true;
    }

    /**
     * Find the environment analytics tracks.
     *
     * @param  Site  $site  Logical site.
     * @return SiteEnvironment|null
     */
    public function productionEnvironment(Site $site): ?SiteEnvironment
    {
        return $site->environments->firstWhere('name', 'production');
    }

    /**
     * Get the public hostname a production environment serves.
     *
     * @param  SiteEnvironment  $environment  Site environment.
     * @return string|null Null when the environment has no public HTTPS address.
     */
    public function host(SiteEnvironment $environment): ?string
    {
        if ($environment->name !== 'production' || ! is_string($environment->url) || ! str_starts_with($environment->url, 'https://')) {
            return null;
        }
        $host = parse_url($environment->url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /**
     * Decide whether the analytics dashboard can be offered for an environment right now.
     *
     * @param  Site  $site  Logical site.
     * @param  SiteEnvironment  $environment  Environment shown.
     * @return bool
     */
    public function offered(Site $site, SiteEnvironment $environment): bool
    {
        return $environment->name === 'production' && $this->host($environment) !== null
            && $this->umami->configured() && $this->entitled($site);
    }

    /**
     * Decide whether the signed-in operator or customer may open an environment's dashboard.
     *
     * @param  Site  $site  Logical site the viewer can already see.
     * @param  SiteEnvironment  $environment  Environment shown.
     * @param  bool  $customer  Whether the viewer is a signed-in customer.
     * @return bool
     */
    public function offeredTo(Site $site, SiteEnvironment $environment, bool $customer): bool
    {
        if (! $this->offered($site, $environment)) {
            return false;
        }
        if ($customer) {
            $membership = PortalMembership::where('organization_id', $site->organization_id)
                ->where('portal_user_id', auth('customer')->id())->first();

            return $membership !== null && $this->customerLevel($membership) !== self::NONE;
        }
        $user = auth('web')->user();

        return $user instanceof User && $this->operatorSiteLevel($user, $site) !== self::NONE;
    }

    /**
     * Resolve a customer's analytics level from an explicit choice or their role's default.
     *
     * @param  PortalMembership  $membership  Customer membership.
     * @return string One of none, read or write.
     */
    public function customerLevel(PortalMembership $membership): string
    {
        return in_array($membership->analytics_access, self::LEVELS, true)
            ? $membership->analytics_access : self::defaultLevel($membership->role);
    }

    /**
     * Give owners and site administrators write access and readers read access by default.
     *
     * @param  string  $role  Customer membership role.
     * @return string One of none, read or write.
     */
    public static function defaultLevel(string $role): string
    {
        return match ($role) {
            'owner', 'site_admin' => self::WRITE,
            'reader' => self::READ,
            default => self::NONE,
        };
    }

    /**
     * Resolve a customer's analytics level for one site.
     *
     * @param  PortalMembership  $membership  Customer membership in the site's organization.
     * @param  Site  $site  Logical site.
     * @return string One of none, read or write.
     */
    public function customerSiteLevel(PortalMembership $membership, Site $site): string
    {
        if ($membership->organization_id !== $site->organization_id
            || ! $this->customers->sites($membership)->whereKey($site->id)->exists()) {
            return self::NONE;
        }

        return $this->customerLevel($membership);
    }

    /**
     * Resolve an operator's analytics level for one site.
     *
     * @param  User  $user  Operator.
     * @param  Site  $site  Logical site.
     * @return string One of none, read, write or admin.
     */
    public function operatorSiteLevel(User $user, Site $site): string
    {
        return match ($user->role) {
            PortalRole::SuperAdmin => self::ADMIN,
            PortalRole::ViewOnly => self::READ,
            PortalRole::OrganizationManager => $site->organization_id !== null
                && $user->organizationAssignments()->where('organization_id', $site->organization_id)->exists() ? self::WRITE : self::NONE,
            default => self::NONE,
        };
    }

    /**
     * Describe the Umami role and team memberships an account should hold.
     *
     * @param  string  $type  Account type: customer or operator.
     * @param  int  $id  Portal user or operator ID.
     * @return array{role: string, teams: array<string, string>}|null Null when the account should not exist.
     */
    public function desired(string $type, int $id): ?array
    {
        return $type === AnalyticsAccount::OPERATOR ? $this->operatorDesired($id) : $this->customerDesired($id);
    }

    /**
     * Describe a customer's Umami access across every organization they belong to.
     *
     * @param  int  $portalUserId  Portal user ID.
     * @return array{role: string, teams: array<string, string>}|null
     */
    private function customerDesired(int $portalUserId): ?array
    {
        $teams = [];
        foreach (PortalMembership::where('portal_user_id', $portalUserId)->get() as $membership) {
            $level = $this->customerLevel($membership);
            if ($level === self::NONE) {
                continue;
            }
            foreach ($this->trackedSites($this->customers->sites($membership)) as $site) {
                $teams[$site->analytics_team_id] = ($teams[$site->analytics_team_id] ?? null) === 'team-member' || $level === self::WRITE
                    ? 'team-member' : 'team-view-only';
            }
        }

        return $this->describe($teams);
    }

    /**
     * Describe an operator's Umami access from their portal role and assignments.
     *
     * @param  int  $userId  Operator ID.
     * @return array{role: string, teams: array<string, string>}|null
     */
    private function operatorDesired(int $userId): ?array
    {
        $user = User::find($userId);
        if ($user === null) {
            return null;
        }
        if ($user->role === PortalRole::SuperAdmin) {
            return ['role' => 'admin', 'teams' => []];
        }
        $query = match ($user->role) {
            PortalRole::OrganizationManager => Site::query()->whereIn('organization_id', $user->organizationAssignments()->select('organization_id')),
            PortalRole::ViewOnly => Site::query(),
            default => null,
        };
        if ($query === null) {
            return null;
        }
        $role = $user->role === PortalRole::OrganizationManager ? 'team-member' : 'team-view-only';

        return $this->describe(array_fill_keys($this->trackedSites($query)->pluck('analytics_team_id')->all(), $role));
    }

    /**
     * List entitled sites that already have an analytics team.
     *
     * @param  Builder<Site>  $query  Sites the account may see.
     * @return Collection<int, Site>
     */
    private function trackedSites(Builder $query): Collection
    {
        if (! $this->umami->configured()) {
            return collect();
        }

        return $query->whereNotNull('analytics_team_id')->with('customerRequest.plan')->get()
            ->filter(fn (Site $site): bool => $this->entitled($site))->values();
    }

    /**
     * Derive the global Umami role from team roles.
     *
     * @param  array<string, string>  $teams  Team ID to team role.
     * @return array{role: string, teams: array<string, string>}|null Null when no team remains.
     */
    private function describe(array $teams): ?array
    {
        if ($teams === []) {
            return null;
        }
        ksort($teams);

        return ['role' => in_array('team-member', $teams, true) ? 'user' : 'view-only', 'teams' => $teams];
    }
}
