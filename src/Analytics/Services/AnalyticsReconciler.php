<?php

namespace MM\Aeris\Analytics\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use MM\Aeris\Analytics\Models\AnalyticsAccount;
use MM\Aeris\Integrations\Umami\Services\Umami;
use MM\Aeris\Integrations\Umami\Services\UmamiClient;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Throwable;

class AnalyticsReconciler
{
    private const IDLE_STATUSES = ['ready', 'stopped', 'removed', 'failed'];

    /**
     * Create the analytics reconciler.
     *
     * @param  Umami  $umami  Umami connection.
     * @param  UmamiClient  $client  Umami API client.
     * @param  AnalyticsAccess  $access  Analytics access policy.
     * @return void
     */
    public function __construct(private Umami $umami, private UmamiClient $client, private AnalyticsAccess $access) {}

    /**
     * Converge Umami teams, websites, site trackers and dashboard accounts with portal state.
     *
     * @return void
     */
    public function run(): void
    {
        $available = $this->umami->configured() && $this->umami->available();
        $inventory = $available ? $this->inventory() : null;
        Site::query()->whereHas('environments', fn ($query) => $query->where('name', 'production'))
            ->with(['customerRequest.plan', 'environments.workerConnection'])
            ->chunkById(100, function ($sites) use ($available, $inventory): void {
                foreach ($sites as $site) {
                    try {
                        $this->reconcileSite($site, $available, $inventory);
                    } catch (Throwable $exception) {
                        Log::warning('Analytics could not be reconciled for a site.', ['site_id' => $site->id, 'error' => $exception->getMessage()]);
                    }
                }
            });
        if (! $available) {
            return;
        }
        AnalyticsAccount::query()->chunkById(100, function ($accounts): void {
            foreach ($accounts as $account) {
                try {
                    $this->syncAccount($account->account_type, $account->account_id);
                } catch (Throwable $exception) {
                    Log::warning('An analytics account could not be synchronised.', ['account_id' => $account->id, 'error' => $exception->getMessage()]);
                }
            }
        });
    }

    /**
     * Converge one site's Umami team, production website and tracker.
     *
     * @param  Site  $site  Logical site with environments loaded.
     * @param  bool  $available  Whether Umami answered.
     * @param  array{teams: array<string, string>, websites: array<string, array{name: string, domain: string}>}|null  $inventory  Existing Umami resources, when listed.
     * @return void
     */
    public function reconcileSite(Site $site, bool $available, ?array $inventory = null): void
    {
        $environment = $this->access->productionEnvironment($site);
        if ($environment === null) {
            return;
        }
        if ($inventory !== null) {
            $this->forgetMissing($site, $environment, $inventory);
        }
        if ($available && $this->access->offered($site, $environment)) {
            $this->provision($site, $environment, $inventory);
        }
        $this->apply($site, $environment);
    }

    /**
     * Create the site's Umami team and production website when missing.
     *
     * @param  Site  $site  Logical site.
     * @param  SiteEnvironment  $environment  Production environment.
     * @param  array{teams: array<string, string>, websites: array<string, array{name: string, domain: string}>}|null  $inventory  Existing Umami resources, when listed.
     * @return void
     */
    public function provision(Site $site, SiteEnvironment $environment, ?array $inventory = null): void
    {
        $host = $this->access->host($environment);
        if ($host === null) {
            return;
        }
        Cache::lock('aeris-analytics-site:'.$site->id, 60)->block(30, function () use ($site, $environment, $host, $inventory): void {
            $site->refresh();
            $environment->refresh();
            $name = Str::limit($site->title ?: $site->slug, 47);
            if ($site->analytics_team_id === null) {
                $team = $this->client->json('POST', '/api/teams', ['name' => $name]);
                $this->requireId($team['id'] ?? null);
                Site::whereKey($site->id)->update(['analytics_team_id' => $team['id']]);
                $site->analytics_team_id = $team['id'];
            } elseif ($inventory !== null && ($inventory['teams'][$site->analytics_team_id] ?? $name) !== $name) {
                $this->client->json('POST', '/api/teams/'.$site->analytics_team_id, ['name' => $name]);
            }
            if ($environment->analytics_website_id === null) {
                $website = $this->client->json('POST', '/api/websites', ['name' => $name, 'domain' => $host, 'teamId' => $site->analytics_team_id]);
                $this->requireId($website['id'] ?? null);
                SiteEnvironment::whereKey($environment->id)->update(['analytics_website_id' => $website['id']]);
                $environment->analytics_website_id = $website['id'];
            } elseif ($inventory !== null && isset($inventory['websites'][$environment->analytics_website_id])
                && $inventory['websites'][$environment->analytics_website_id] !== ['name' => $name, 'domain' => $host]) {
                $this->client->json('POST', '/api/websites/'.$environment->analytics_website_id, ['name' => $name, 'domain' => $host]);
            }
        });
    }

    /**
     * Push the tracker configuration to the worker when it changed and the environment is idle.
     *
     * @param  Site  $site  Logical site.
     * @param  SiteEnvironment  $environment  Production environment.
     * @return void
     */
    private function apply(Site $site, SiteEnvironment $environment): void
    {
        $scriptUrl = $this->umami->scriptUrl();
        $enabled = $scriptUrl !== null && $environment->analytics_website_id !== null && $this->access->offered($site, $environment);
        $desired = $enabled ? ['script_url' => $scriptUrl, 'website_id' => $environment->analytics_website_id] : null;
        $hash = self::configHash($desired);
        if (hash_equals($hash, $environment->analytics_applied ?? self::configHash(null))) {
            return;
        }
        if (! $environment->worker_claim_confirmed || $environment->worker_deletion_pending || $environment->worker_action_pending !== null
            || ! in_array($environment->status, self::IDLE_STATUSES, true) || $environment->workerConnection === null
            || ! is_string($environment->worker_site_slug) || $environment->worker_site_slug === '') {
            return;
        }
        AerisWorker::forConnection($environment->workerConnection)
            ->updateAnalytics($environment->worker_site_slug, $desired['script_url'] ?? null, $desired['website_id'] ?? null);
        SiteEnvironment::whereKey($environment->id)->update(['analytics_applied' => $hash]);
        $environment->analytics_applied = $hash;
    }

    /**
     * Ensure a dashboard account exists with exactly the role and teams its portal access allows.
     *
     * @param  string  $type  Account type: customer or operator.
     * @param  int  $id  Portal user or operator ID.
     * @param  bool  $force  Compare with Umami even when nothing changed locally.
     * @param  bool  $create  Create the account when it does not exist yet.
     * @return AnalyticsAccount|null Null when the person has no analytics access.
     */
    public function syncAccount(string $type, int $id, bool $force = false, bool $create = false): ?AnalyticsAccount
    {
        return Cache::lock('aeris-analytics-account:'.$type.':'.$id, 60)->block(30, function () use ($type, $id, $force, $create): ?AnalyticsAccount {
            $account = AnalyticsAccount::where('account_type', $type)->where('account_id', $id)->first();
            $desired = $this->access->desired($type, $id);
            if ($desired === null) {
                if ($account !== null) {
                    $this->deleteUser($account->umami_user_id);
                    $account->delete();
                }

                return null;
            }
            if ($account === null) {
                if (! $create) {
                    return null;
                }
                $account = $this->createAccount($type, $id, $desired['role']);
                $force = true;
            }
            $hash = hash('sha256', json_encode($desired, JSON_THROW_ON_ERROR));
            if (! $force && $account->synced_hash !== null && hash_equals($account->synced_hash, $hash)) {
                return $account;
            }
            if ($account->role !== $desired['role']) {
                $response = $this->client->request('POST', '/api/users/'.$account->umami_user_id, ['role' => $desired['role']]);
                if ($response->status() === 404) {
                    $account->delete();

                    return $create ? $this->syncAccount($type, $id, true, true) : null;
                }
                $this->expect($response->successful(), 'Umami did not update the user role.');
                $account->role = $desired['role'];
            }
            $this->syncTeams($account->umami_user_id, $desired['teams']);
            $account->forceFill(['synced_hash' => $hash])->save();

            return $account;
        });
    }

    /**
     * Sign in as a dashboard account, resetting its password when Umami no longer accepts it.
     *
     * @param  AnalyticsAccount  $account  Synchronised account.
     * @return string The account's bearer token.
     */
    public function token(AnalyticsAccount $account): string
    {
        try {
            return $this->client->login($account->username, $account->password);
        } catch (RuntimeException) {
            $password = self::password();
            $response = $this->client->request('POST', '/api/users/'.$account->umami_user_id, ['password' => $password]);
            $this->expect($response->successful(), 'Umami did not reset the analytics account password.');
            $account->forceFill(['password' => $password])->save();

            return $this->client->login($account->username, $password);
        }
    }

    /**
     * Delete an Umami team and every website it owns.
     *
     * @param  string  $teamId  Umami team ID.
     * @return void
     */
    public function deleteTeam(string $teamId): void
    {
        $this->requireId($teamId);
        $response = $this->client->request('DELETE', '/api/teams/'.$teamId);
        $this->expect($response->successful() || $response->status() === 404, 'Umami did not delete the team.');
    }

    /**
     * Delete an Umami website and its collected data.
     *
     * @param  string  $websiteId  Umami website ID.
     * @return void
     */
    public function deleteWebsite(string $websiteId): void
    {
        $this->requireId($websiteId);
        $response = $this->client->request('DELETE', '/api/websites/'.$websiteId);
        $this->expect($response->successful() || $response->status() === 404, 'Umami did not delete the website.');
    }

    /**
     * Hash a tracker configuration; null means disabled.
     *
     * @param  array{script_url: string, website_id: string}|null  $config  Tracker configuration.
     * @return string
     */
    public static function configHash(?array $config): string
    {
        return hash('sha256', json_encode($config ?? ['script_url' => '', 'website_id' => ''], JSON_THROW_ON_ERROR));
    }

    /**
     * List existing Umami teams and websites so stale identifiers can be detected.
     *
     * @return array{teams: array<string, string>, websites: array<string, array{name: string, domain: string}>}|null Null when listing failed.
     */
    private function inventory(): ?array
    {
        try {
            $teams = [];
            foreach ($this->client->all('/api/admin/teams') as $team) {
                if (UmamiClient::validId($team['id'] ?? null)) {
                    $teams[$team['id']] = (string) ($team['name'] ?? '');
                }
            }
            $websites = [];
            foreach ($this->client->all('/api/admin/websites') as $website) {
                if (UmamiClient::validId($website['id'] ?? null)) {
                    $websites[$website['id']] = ['name' => (string) ($website['name'] ?? ''), 'domain' => (string) ($website['domain'] ?? '')];
                }
            }

            return ['teams' => $teams, 'websites' => $websites];
        } catch (Throwable $exception) {
            Log::warning('Umami teams and websites could not be listed.', ['error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Forget team and website identifiers Umami no longer has, so they are recreated.
     *
     * @param  Site  $site  Logical site.
     * @param  SiteEnvironment  $environment  Production environment.
     * @param  array{teams: array<string, string>, websites: array<string, array{name: string, domain: string}>}  $inventory  Existing Umami resources.
     * @return void
     */
    private function forgetMissing(Site $site, SiteEnvironment $environment, array $inventory): void
    {
        if ($site->analytics_team_id !== null && ! isset($inventory['teams'][$site->analytics_team_id])) {
            Site::whereKey($site->id)->update(['analytics_team_id' => null]);
            $site->analytics_team_id = null;
        }
        if ($environment->analytics_website_id !== null && ($site->analytics_team_id === null || ! isset($inventory['websites'][$environment->analytics_website_id]))) {
            SiteEnvironment::whereKey($environment->id)->update(['analytics_website_id' => null]);
            $environment->analytics_website_id = null;
        }
    }

    /**
     * Create an Umami user with a unique username and random password.
     *
     * @param  string  $type  Account type: customer or operator.
     * @param  int  $id  Portal user or operator ID.
     * @param  string  $role  Global Umami role.
     * @return AnalyticsAccount
     */
    private function createAccount(string $type, int $id, string $role): AnalyticsAccount
    {
        $username = 'aeris-'.($type === AnalyticsAccount::OPERATOR ? 'o' : 'c').'-'.$id.'-'.bin2hex(random_bytes(4));
        $password = self::password();
        $user = $this->client->json('POST', '/api/users', ['username' => $username, 'password' => $password, 'role' => $role]);
        $this->requireId($user['id'] ?? null);
        try {
            return AnalyticsAccount::create(['account_type' => $type, 'account_id' => $id, 'umami_user_id' => $user['id'],
                'username' => $username, 'password' => $password, 'role' => $role]);
        } catch (Throwable $exception) {
            $this->deleteUser($user['id']);

            throw $exception;
        }
    }

    /**
     * Add, update and remove the user's team memberships to match the desired set.
     *
     * @param  string  $userId  Umami user ID.
     * @param  array<string, string>  $desired  Team ID to team role.
     * @return void
     */
    private function syncTeams(string $userId, array $desired): void
    {
        $current = [];
        foreach ($this->client->all('/api/users/'.$userId.'/teams') as $team) {
            foreach ($team['members'] ?? [] as $member) {
                if (($member['userId'] ?? null) === $userId && UmamiClient::validId($team['id'] ?? null)) {
                    $current[$team['id']] = (string) ($member['role'] ?? '');
                }
            }
        }
        foreach ($current as $teamId => $role) {
            if (! isset($desired[$teamId])) {
                $response = $this->client->request('DELETE', '/api/teams/'.$teamId.'/users/'.$userId);
                $this->expect($response->successful() || $response->status() === 404, 'Umami did not remove a team member.');
            } elseif ($role !== $desired[$teamId]) {
                $this->client->json('POST', '/api/teams/'.$teamId.'/users/'.$userId, ['role' => $desired[$teamId]]);
            }
        }
        foreach ($desired as $teamId => $role) {
            if (! isset($current[$teamId])) {
                $this->client->json('POST', '/api/teams/'.$teamId.'/users', ['userId' => $userId, 'role' => $role]);
            }
        }
    }

    /**
     * Delete an Umami user, treating an already missing user as deleted.
     *
     * @param  string  $userId  Umami user ID.
     * @return void
     */
    private function deleteUser(string $userId): void
    {
        $this->requireId($userId);
        $response = $this->client->request('DELETE', '/api/users/'.$userId);
        $this->expect($response->successful() || $response->status() === 404, 'Umami did not delete the user.');
    }

    /**
     * Generate a dashboard account password nobody needs to know.
     *
     * @return string
     */
    private static function password(): string
    {
        return Str::password(40, symbols: false);
    }

    /**
     * Reject identifiers Umami did not return as UUIDs.
     *
     * @param  mixed  $id  Candidate identifier.
     * @return void
     */
    private function requireId(mixed $id): void
    {
        $this->expect(UmamiClient::validId($id), 'Umami returned an invalid identifier.');
    }

    /**
     * Throw when an Umami response was not acceptable.
     *
     * @param  bool  $condition  Whether the response was acceptable.
     * @param  string  $message  Failure description.
     * @return void
     */
    private function expect(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
