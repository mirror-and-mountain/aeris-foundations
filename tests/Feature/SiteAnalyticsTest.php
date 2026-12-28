<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MM\Aeris\Analytics\Jobs\DeleteAnalyticsResource;
use MM\Aeris\Analytics\Jobs\ReconcileAnalytics;
use MM\Aeris\Analytics\Models\AnalyticsAccount;
use MM\Aeris\Analytics\Services\AnalyticsAccess;
use MM\Aeris\Analytics\Services\AnalyticsReconciler;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class SiteAnalyticsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    private const INTERNAL = 'http://analytics.internal:3000';

    private const PUBLIC = 'https://analytics.example.test';

    private const ADMIN_ID = '00000000-0000-4000-8000-000000000001';

    private Organization $org;

    private Site $site;

    private SiteEnvironment $production;

    /** @var array<string, array{name: string, members: array<string, string>}> */
    private array $teams = [];

    /** @var array<string, array{name: string, domain: string, teamId: string}> */
    private array $websites = [];

    /** @var array<string, array{username: string, password: string, role: string}> */
    private array $users = [];

    /** @var array<int, array<string, mixed>> */
    private array $pushes = [];

    private bool $umamiUp = true;

    /**
     * Create one operator site with a public production environment and a fake Umami and worker.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $setting = PortalSetting::current();
        $setting->id = 1;
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
        $this->requireManagementMfa(false);
        Bus::fake([ReconcileAnalytics::class, DeleteAnalyticsResource::class]);
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->respond($request));
        $this->org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $this->site = $this->org->sites()->create(['application' => 'meros', 'title' => 'Shop', 'slug' => 'shop']);
        $this->production = $this->site->environments()->create(['name' => 'production', 'worker_site_slug' => 'shop',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18090, 'url' => 'https://shop.example.test']);
        $this->site->update(['root_environment_id' => $this->production->id]);
    }

    /**
     * Customer and operator levels follow roles, assignments and explicit overrides, and map to Umami roles.
     *
     * @return void
     */
    public function test_access_levels_follow_roles_assignments_and_overrides(): void
    {
        $this->configure();
        $other = $this->org->sites()->create(['application' => 'meros', 'title' => 'Blog', 'slug' => 'blog']);
        $this->site->forceFill(['analytics_team_id' => $teamA = (string) Str::uuid()])->save();
        $other->forceFill(['analytics_team_id' => $teamB = (string) Str::uuid()])->save();
        $access = app(AnalyticsAccess::class);

        $owner = $this->membership('owner');
        $reader = $this->membership('reader');
        $admin = $this->membership('site_admin', [$this->site]);
        $this->assertSame([AnalyticsAccess::WRITE, AnalyticsAccess::READ, AnalyticsAccess::WRITE],
            [$access->customerLevel($owner), $access->customerLevel($reader), $access->customerLevel($admin)]);
        $this->assertSame(AnalyticsAccess::WRITE, $access->customerSiteLevel($admin, $this->site));
        $this->assertSame(AnalyticsAccess::NONE, $access->customerSiteLevel($admin, $other));
        $this->assertSame(['role' => 'user', 'teams' => [$teamA => 'team-member']], $access->desired(AnalyticsAccount::CUSTOMER, $admin->portal_user_id));
        $this->assertSame('view-only', $access->desired(AnalyticsAccount::CUSTOMER, $reader->portal_user_id)['role']);
        $this->assertEqualsCanonicalizing([$teamA, $teamB], array_keys($access->desired(AnalyticsAccount::CUSTOMER, $owner->portal_user_id)['teams']));

        $owner->update(['analytics_access' => AnalyticsAccess::READ]);
        $this->assertSame(['role' => 'view-only', 'teams' => array_fill_keys(collect([$teamA, $teamB])->sort()->values()->all(), 'team-view-only')],
            $access->desired(AnalyticsAccount::CUSTOMER, $owner->portal_user_id));
        $reader->update(['analytics_access' => AnalyticsAccess::NONE]);
        $this->assertNull($access->desired(AnalyticsAccount::CUSTOMER, $reader->portal_user_id));

        $operator = $this->operator(PortalRole::SuperAdmin);
        $this->assertSame(['role' => 'admin', 'teams' => []], $access->desired(AnalyticsAccount::OPERATOR, $operator->id));
        $operator->update(['role' => PortalRole::ViewOnly]);
        $this->assertSame(AnalyticsAccess::READ, $access->operatorSiteLevel($operator, $this->site));
        $this->assertSame('view-only', $access->desired(AnalyticsAccount::OPERATOR, $operator->id)['role']);
        $operator->update(['role' => PortalRole::OrganizationManager]);
        $this->assertSame(AnalyticsAccess::NONE, $access->operatorSiteLevel($operator, $this->site));
        $this->assertNull($access->desired(AnalyticsAccount::OPERATOR, $operator->id));
        $operator->organizationAssignments()->create(['organization_id' => $this->org->id]);
        $this->assertSame(AnalyticsAccess::WRITE, $access->operatorSiteLevel($operator, $this->site));
        $this->assertSame('team-member', $access->desired(AnalyticsAccount::OPERATOR, $operator->id)['teams'][$teamA]);
    }

    /**
     * Analytics is offered only for configured Umami, public HTTPS production environments and entitled plans.
     *
     * @return void
     */
    public function test_offer_requires_configuration_public_production_and_an_entitled_plan(): void
    {
        $access = app(AnalyticsAccess::class);
        $this->assertFalse($access->offered($this->site, $this->production));
        $this->configure();
        $this->assertTrue($access->offered($this->site->fresh(), $this->production));
        $this->assertSame('shop.example.test', $access->host($this->production));

        $this->production->url = 'http://localhost:18090';
        $this->assertFalse($access->offered($this->site, $this->production));
        $this->production->refresh();
        $staging = $this->site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'shop-staging',
            'status' => 'ready', 'port' => 18091, 'url' => 'https://staging.shop.example.test']);
        $this->assertFalse($access->offered($this->site, $staging));

        $plan = $this->planRequest(false)->plan;
        $this->assertFalse($access->offered($this->site->fresh(), $this->production));
        $plan->update(['includes_analytics' => true]);
        $this->assertTrue($access->offered($this->site->fresh(), $this->production));
    }

    /**
     * The settings page validates addresses, keeps a saved password, checks the connection and queues reconciliation.
     *
     * @return void
     */
    public function test_integration_settings_save_check_and_disconnect(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $page = route('settings.integrations.umami');
        $this->get($page)->assertOk()->assertSee(Copy::text('pages.integrations.umami.title'));
        $input = ['url' => self::INTERNAL, 'public_url' => self::PUBLIC, 'username' => 'admin', 'password' => 'admin-password'];
        $update = route('settings.integrations.umami.update');
        $this->put($update, ['public_url' => 'http://analytics.example.test'] + $input)->assertSessionHasErrors('public_url');
        $this->put($update, ['url' => 'ftp://analytics'] + $input)->assertSessionHasErrors('url');
        $this->put($update, ['password' => ''] + $input)->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('integrations', ['provider' => 'umami']);
        Bus::assertNotDispatched(ReconcileAnalytics::class);

        $this->put($update, $input)->assertRedirect($page)->assertSessionHasNoErrors();
        $this->put($update, ['password' => ''] + $input)->assertSessionHasNoErrors();
        $integration = Integration::where('provider', 'umami')->sole();
        $this->assertSame('admin-password', $integration->credentials['password']);
        $this->assertStringNotContainsString('admin-password', (string) $integration->getRawOriginal('credentials'));
        $this->get($page)->assertOk()->assertDontSee('admin-password');
        Bus::assertDispatched(ReconcileAnalytics::class);

        $this->post(route('settings.integrations.umami.check'))->assertSessionHas('status_type', 'success');
        $this->assertSame('ready', $integration->fresh()->settings['check_status']);
        $this->put($update, ['password' => 'wrong-password'] + $input);
        $this->post(route('settings.integrations.umami.check'))->assertSessionHas('status_type', 'warning')
            ->assertSessionHas('status', Copy::text('pages.integrations.umami.checks.credentials'));

        $this->delete(route('settings.integrations.umami.destroy'))->assertRedirect($page);
        $this->assertDatabaseMissing('integrations', ['provider' => 'umami']);
    }

    /**
     * Reconciliation creates the team and website once, pushes the tracker only on change and repairs drift.
     *
     * @return void
     */
    public function test_reconciliation_provisions_resources_pushes_trackers_and_repairs_drift(): void
    {
        $this->configure();
        $reconciler = app(AnalyticsReconciler::class);
        $reconciler->run();
        $this->site->refresh();
        $this->production->refresh();
        $this->assertSame(['name' => 'Shop', 'members' => []], $this->teams[$this->site->analytics_team_id]);
        $this->assertSame(['name' => 'Shop', 'domain' => 'shop.example.test', 'teamId' => $this->site->analytics_team_id],
            $this->websites[$this->production->analytics_website_id]);
        $this->assertSame([['script_url' => self::PUBLIC.'/script.js', 'website_id' => $this->production->analytics_website_id]], $this->pushes);

        $reconciler->run();
        $this->assertCount(1, $this->teams);
        $this->assertCount(1, $this->websites);
        $this->assertCount(1, $this->pushes);

        $this->site->update(['title' => 'Shop Front']);
        $this->production->update(['url' => 'https://www.shop.example.test']);
        $reconciler->run();
        $this->assertSame('Shop Front', $this->teams[$this->site->analytics_team_id]['name']);
        $this->assertSame('www.shop.example.test', $this->websites[$this->production->analytics_website_id]['domain']);
        $this->assertCount(1, $this->pushes);

        $this->websites = [];
        $reconciler->run();
        $this->production->refresh();
        $this->assertCount(1, $this->websites);
        $this->assertArrayHasKey($this->production->analytics_website_id, $this->websites);
        $this->assertSame($this->production->analytics_website_id, end($this->pushes)['website_id']);

        $this->planRequest(false);
        $this->production->update(['worker_action_pending' => 'backup']);
        $reconciler->run();
        $this->assertCount(2, $this->pushes);
        $this->production->update(['worker_action_pending' => null]);
        $reconciler->run();
        $this->assertSame(['script_url' => '', 'website_id' => ''], end($this->pushes));
        $this->assertSame(AnalyticsReconciler::configHash(null), $this->production->fresh()->analytics_applied);
    }

    /**
     * Dashboard accounts follow access changes and are removed when access ends.
     *
     * @return void
     */
    public function test_accounts_follow_access_changes(): void
    {
        $this->configure();
        $reconciler = app(AnalyticsReconciler::class);
        $reconciler->run();
        $team = $this->site->fresh()->analytics_team_id;
        $membership = $this->membership('owner');

        $this->assertNull($reconciler->syncAccount(AnalyticsAccount::CUSTOMER, $membership->portal_user_id));
        $account = $reconciler->syncAccount(AnalyticsAccount::CUSTOMER, $membership->portal_user_id, create: true);
        $this->assertMatchesRegularExpression('/\Aaeris-c-'.$membership->portal_user_id.'-[0-9a-f]{8}\z/', $account->username);
        $this->assertSame('user', $this->users[$account->umami_user_id]['role']);
        $this->assertSame([$account->umami_user_id => 'team-member'], $this->teams[$team]['members']);
        $this->assertStringNotContainsString($account->password, (string) $account->getRawOriginal('password'));

        $membership->update(['analytics_access' => AnalyticsAccess::READ]);
        $reconciler->run();
        $this->assertSame('view-only', $this->users[$account->umami_user_id]['role']);
        $this->assertSame([$account->umami_user_id => 'team-view-only'], $this->teams[$team]['members']);

        $this->teams[$team]['members'] = [];
        $reconciler->run();
        $this->assertSame([], $this->teams[$team]['members']);
        $reconciler->syncAccount(AnalyticsAccount::CUSTOMER, $membership->portal_user_id, force: true);
        $this->assertSame([$account->umami_user_id => 'team-view-only'], $this->teams[$team]['members']);

        $membership->update(['analytics_access' => AnalyticsAccess::NONE]);
        $reconciler->run();
        $this->assertSame([], $this->users);
        $this->assertDatabaseCount('analytics_accounts', 0);
    }

    /**
     * Opening the dashboard hands the browser a one-time code the proxy exchanges for the account token.
     *
     * @return void
     */
    public function test_dashboard_handoff_issues_a_one_time_code(): void
    {
        $this->configure();
        $membership = $this->membership('owner');
        $this->signInCustomer($membership->user);
        $page = route('customer.sites.show', [$this->org->id, $this->site->id]);
        $open = route('customer.sites.environments.analytics', [$this->org->id, $this->site->id, $this->production->id]);
        $this->get($page)->assertOk()->assertSee($open);

        $location = $this->post($open)->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::PUBLIC.'/aeris/sign-in#', $location);
        $code = Str::after($location, '#');
        $account = AnalyticsAccount::sole();
        $website = $this->production->fresh()->analytics_website_id;
        $this->assertNotNull($website);

        $this->postJson('/analytics/redeem', ['code' => $code])->assertOk()
            ->assertExactJson(['token' => 'token-'.$account->umami_user_id, 'url' => '/websites/'.$website])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/analytics/redeem', ['code' => $code])->assertNotFound();
        $this->postJson('/analytics/redeem', ['code' => 'short'])->assertNotFound();

        $this->users[$account->umami_user_id]['password'] = 'changed-elsewhere';
        $code = Str::after($this->post($open)->headers->get('Location'), '#');
        $this->postJson('/analytics/redeem', ['code' => $code])->assertOk()->assertJson(['token' => 'token-'.$account->umami_user_id]);
        $this->assertSame($account->fresh()->password, $this->users[$account->umami_user_id]['password']);

        $this->travel(61)->seconds();
        $this->postJson('/analytics/redeem', ['code' => $code])->assertNotFound();
    }

    /**
     * Customers without analytics access, unentitled plans and unconfigured instances get no dashboard.
     *
     * @return void
     */
    public function test_dashboard_is_hidden_and_refused_without_access(): void
    {
        $membership = $this->membership('reader');
        $this->signInCustomer($membership->user);
        $page = route('customer.sites.show', [$this->org->id, $this->site->id]);
        $open = route('customer.sites.environments.analytics', [$this->org->id, $this->site->id, $this->production->id]);
        $this->get($page)->assertOk()->assertDontSee($open);
        $this->post($open)->assertNotFound();

        $this->configure();
        $membership->update(['analytics_access' => AnalyticsAccess::NONE]);
        $this->get($page)->assertOk()->assertDontSee($open);
        $this->post($open)->assertForbidden();

        $membership->update(['analytics_access' => null]);
        $this->get($page)->assertOk()->assertSee($open);
        $this->umamiUp = false;
        $this->from($page)->post($open)->assertRedirect($page)
            ->assertSessionHasErrors(['analytics' => Copy::text('messages.analytics.unavailable')]);
        $this->assertDatabaseCount('analytics_accounts', 0);
    }

    /**
     * View-only operators may open the dashboard; unassigned organization managers may not.
     *
     * @return void
     */
    public function test_operator_dashboard_access_follows_portal_role(): void
    {
        $this->configure();
        $operator = $this->operator(PortalRole::ViewOnly);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $page = route('organizations.sites.show', [$this->org->id, $this->site->id]);
        $open = route('organizations.sites.environments.analytics', [$this->org->id, $this->site->id, $this->production->id]);
        $this->get($page)->assertOk()->assertSee($open);
        $this->assertStringStartsWith(self::PUBLIC.'/aeris/sign-in#', $this->post($open)->headers->get('Location'));
        $this->assertSame('view-only', $this->users[AnalyticsAccount::sole()->umami_user_id]['role']);

        $operator->update(['role' => PortalRole::SuperAdmin]);
        $this->post($open)->assertRedirect();
        $this->assertSame('admin', $this->users[AnalyticsAccount::sole()->umami_user_id]['role']);
    }

    /**
     * Owners can override a member's analytics access; invalid levels are rejected.
     *
     * @return void
     */
    public function test_owner_sets_member_analytics_access(): void
    {
        $this->configure();
        $owner = $this->membership('owner');
        $reader = $this->membership('reader');
        $this->signInCustomer($owner->user);
        $update = route('customer.members.update', [$this->org->id, $reader->id]);
        $this->patch($update, ['role' => 'reader', 'analytics_access' => 'admin'])->assertSessionHasErrors('analytics_access');
        $this->patch($update, ['role' => 'reader', 'analytics_access' => 'write'])->assertSessionHasNoErrors();
        $this->assertSame('write', $reader->fresh()->analytics_access);
        $this->get(route('customer.members.show', [$this->org->id, $reader->id]))->assertOk()
            ->assertSee(Copy::text('pages.customer-portals.analytics-access-levels.write'));
        $this->patch($update, ['role' => 'reader', 'analytics_access' => ''])->assertSessionHasNoErrors();
        $this->assertNull($reader->fresh()->analytics_access);
    }

    /**
     * Model changes queue reconciliation only when Umami is configured; deletions remove Umami resources.
     *
     * @return void
     */
    public function test_changes_queue_reconciliation_only_when_configured(): void
    {
        $this->site->update(['title' => 'Renamed']);
        Bus::assertNotDispatched(ReconcileAnalytics::class);

        $this->configure();
        $this->site->update(['title' => 'Renamed again']);
        Bus::assertDispatched(ReconcileAnalytics::class);

        $this->site->forceFill(['analytics_team_id' => $team = (string) Str::uuid()])->save();
        $this->production->forceFill(['analytics_website_id' => $website = (string) Str::uuid()])->save();
        $this->production->delete();
        Bus::assertDispatched(DeleteAnalyticsResource::class, fn ($job) => $job->kind === DeleteAnalyticsResource::WEBSITE && $job->id === $website);
        $this->site->delete();
        Bus::assertDispatched(DeleteAnalyticsResource::class, fn ($job) => $job->kind === DeleteAnalyticsResource::TEAM && $job->id === $team);
    }

    /**
     * Configure Umami through environment settings.
     *
     * @return void
     */
    private function configure(): void
    {
        config(['aeris.analytics' => ['url' => self::INTERNAL, 'public_url' => self::PUBLIC, 'username' => 'admin', 'password' => 'admin-password']]);
    }

    /**
     * Create a verified customer with a membership in the organization.
     *
     * @param  string  $role  Membership role.
     * @param  array<int, Site>  $sites  Sites assigned to a site administrator.
     * @return PortalMembership
     */
    private function membership(string $role, array $sites = []): PortalMembership
    {
        $user = PortalUser::create(['name' => $role, 'email' => $role.'@example.test', 'password' => 'customer-password']);
        $user->forceFill(['email_verified_at' => now()])->saveOrFail();
        $membership = PortalMembership::create(['organization_id' => $this->org->id, 'portal_user_id' => $user->id, 'role' => $role]);
        $membership->sites()->attach(collect($sites)->pluck('id')->all());

        return $membership;
    }

    /**
     * Create an operator with a portal role.
     *
     * @param  PortalRole  $role  Operator role.
     * @return User
     */
    private function operator(PortalRole $role): User
    {
        return User::create(['name' => 'Operator', 'role' => $role, 'email' => 'operator@example.test', 'password' => 'example-password']);
    }

    /**
     * Attach a customer plan request to the site.
     *
     * @param  bool  $analytics  Whether the plan includes analytics.
     * @return PortalSiteRequest
     */
    private function planRequest(bool $analytics): PortalSiteRequest
    {
        $user = PortalUser::create(['name' => 'Requester', 'email' => 'requester@example.test', 'password' => 'customer-password']);
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Business', 'enabled' => true, 'currency' => 'GBP',
            'monthly_price' => 4900, 'environments' => ['production' => 'basic'], 'includes_analytics' => $analytics]);

        return PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $this->org->id, 'portal_user_id' => $user->id,
            'portal_plan_id' => $plan->id, 'site_id' => $this->site->id, 'title' => 'Shop', 'slug' => 'shop', 'admin_user' => 'admin',
            'admin_email' => 'admin@example.test', 'status' => 'submitted', 'plan_snapshot' => ['name' => 'Business', 'currency' => 'GBP',
                'price' => 4900, 'period' => 'monthly', 'environments' => [], 'includes_analytics' => $analytics]]);
    }

    /**
     * Authenticate a customer with a valid password-version session.
     *
     * @param  PortalUser  $user  Customer to sign in.
     * @return void
     */
    private function signInCustomer(PortalUser $user): void
    {
        $this->actingAs($user, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $user->password, config('app.key'))]);
    }

    /**
     * Answer worker and Umami API calls from in-memory state.
     *
     * @param  Request  $request  Outgoing request.
     * @return mixed Fake response.
     */
    private function respond(Request $request): mixed
    {
        $url = $request->url();
        if ($request->method() === 'PUT' && $url === 'https://worker.example/v1/sites/shop/analytics') {
            $this->pushes[] = $request->data();

            return Http::response(['application' => 'meros', 'slug' => 'shop', 'title' => 'Shop', 'port' => 18090,
                'url' => $this->production->fresh()->url, 'status' => 'ready', 'analytics' => $request->data()]);
        }
        if (! str_starts_with($url, self::INTERNAL.'/api/') || ! $this->umamiUp) {
            return Http::response(null, 503);
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $method = $request->method();
        $data = $method === 'GET' || $method === 'DELETE' ? [] : $request->data();
        if ($path === '/api/heartbeat') {
            return Http::response(['ok' => true]);
        }
        if ($path === '/api/auth/login') {
            if ($data['username'] === 'admin' && $data['password'] === 'admin-password') {
                return Http::response(['token' => 'admin-token', 'user' => ['id' => self::ADMIN_ID, 'isAdmin' => true]]);
            }
            foreach ($this->users as $id => $user) {
                if ($user['username'] === $data['username'] && $user['password'] === $data['password']) {
                    return Http::response(['token' => 'token-'.$id, 'user' => ['id' => $id, 'isAdmin' => $user['role'] === 'admin']]);
                }
            }

            return Http::response(['error' => 'invalid'], 401);
        }
        if ($request->header('Authorization') !== ['Bearer admin-token']) {
            return Http::response(null, 401);
        }
        $id = '([0-9a-f-]{36})';

        return match (true) {
            $method === 'GET' && $path === '/api/admin/teams' => $this->page(collect($this->teams)->map(fn ($team, $key) => ['id' => $key, 'name' => $team['name']])),
            $method === 'GET' && $path === '/api/admin/websites' => $this->page(collect($this->websites)->map(fn ($site, $key) => ['id' => $key] + $site)),
            $method === 'POST' && $path === '/api/teams' => $this->create($this->teams, ['name' => $data['name'], 'members' => []]),
            $method === 'POST' && $path === '/api/websites' => $this->create($this->websites, ['name' => $data['name'], 'domain' => $data['domain'], 'teamId' => $data['teamId']]),
            $method === 'POST' && $path === '/api/users' => $this->create($this->users, ['username' => $data['username'], 'password' => $data['password'], 'role' => $data['role']]),
            (bool) preg_match("#\A/api/teams/$id/users/$id\z#", $path, $m) => $this->teamMember($method, $m[1], $m[2], $data),
            (bool) preg_match("#\A/api/teams/$id/users\z#", $path, $m) => $this->teamMember($method, $m[1], $data['userId'], $data),
            (bool) preg_match("#\A/api/users/$id/teams\z#", $path, $m) => $this->page(collect($this->teams)
                ->filter(fn ($team) => isset($team['members'][$m[1]]))
                ->map(fn ($team, $key) => ['id' => $key, 'members' => collect($team['members'])->map(fn ($role, $user) => ['userId' => $user, 'role' => $role])->values()->all()])),
            (bool) preg_match("#\A/api/(teams|websites|users)/$id\z#", $path, $m) => $this->update($m[1], $m[2], $method, $data),
            default => Http::response(null, 404),
        };
    }

    /**
     * Return a paged Umami list.
     *
     * @param  Collection<array-key, array<string, mixed>>  $rows  Rows.
     * @return mixed
     */
    private function page($rows): mixed
    {
        return Http::response(['data' => $rows->values()->all(), 'count' => $rows->count(), 'page' => 1, 'pageSize' => 200]);
    }

    /**
     * Store a new resource under a fresh UUID.
     *
     * @param  array<string, array<string, mixed>>  $store  Resource store.
     * @param  array<string, mixed>  $row  Resource fields.
     * @return mixed
     */
    private function create(array &$store, array $row): mixed
    {
        $id = (string) Str::uuid();
        $store[$id] = $row;

        return Http::response(['id' => $id] + $row);
    }

    /**
     * Add, update or remove a team member.
     *
     * @param  string  $method  HTTP method.
     * @param  string  $team  Team ID.
     * @param  string  $user  User ID.
     * @param  array<string, mixed>  $data  Request body.
     * @return mixed
     */
    private function teamMember(string $method, string $team, string $user, array $data): mixed
    {
        if (! isset($this->teams[$team])) {
            return Http::response(null, 404);
        }
        if ($method === 'DELETE') {
            unset($this->teams[$team]['members'][$user]);
        } else {
            $this->teams[$team]['members'][$user] = $data['role'];
        }

        return Http::response(['ok' => true]);
    }

    /**
     * Update or delete a team, website or user.
     *
     * @param  string  $kind  Resource kind.
     * @param  string  $id  Resource ID.
     * @param  string  $method  HTTP method.
     * @param  array<string, mixed>  $data  Request body.
     * @return mixed
     */
    private function update(string $kind, string $id, string $method, array $data): mixed
    {
        if (! isset($this->{$kind}[$id])) {
            return Http::response(null, 404);
        }
        if ($method === 'DELETE') {
            unset($this->{$kind}[$id]);
            if ($kind === 'teams') {
                $this->websites = array_filter($this->websites, fn ($website) => $website['teamId'] !== $id);
            }
            if ($kind === 'users') {
                foreach ($this->teams as $team => $row) {
                    unset($this->teams[$team]['members'][$id]);
                }
            }
        } else {
            $this->{$kind}[$id] = array_replace($this->{$kind}[$id], $data);
        }

        return Http::response(['ok' => true]);
    }
}
