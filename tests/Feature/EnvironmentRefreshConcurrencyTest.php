<?php

namespace Tests\Feature;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Workers\Models\WorkerConnection;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class EnvironmentRefreshConcurrencyTest extends TestCase
{
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertSuccessful();
    }

    /**
     * Retry the whole authorization transaction after a concurrent status update.
     *
     * @param  bool  $organizationScoped  Use an organization-scoped site.
     * @param  bool  $persistentLock  Keep failing after all retry attempts.
     * @return void
     */
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    public function test_browser_refresh_retries_a_database_lock_without_repeating_a_worker_mutation(bool $organizationScoped, bool $persistentLock): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config(['aeris.organizations_enabled' => true, 'aeris.users_enabled' => true,
            'services.aeris_worker.local_portal_enabled' => true]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $site = $organizationScoped
            ? $organization->sites()->create(['title' => 'Example', 'slug' => 'example'])
            : Site::create(['title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'provisioning',
            'port' => 18082, 'url' => 'http://localhost:18082']);
        Http::fake(['https://worker.example/v1/sites/example' => Http::response([
            'slug' => 'example', 'title' => 'Example', 'port' => 18082, 'url' => 'http://localhost:18082',
            'status' => 'ready', 'error' => null,
        ])]);
        $attempts = 0;
        DB::listen(function (QueryExecuted $query) use (&$attempts, $persistentLock): void {
            if (str_starts_with($query->sql, 'update "site_environments"')) {
                $attempts++;
                if (! $persistentLock && $attempts > 1) {
                    return;
                }
                throw new DeadlockException('database is locked');
            }
        });

        $path = $organizationScoped ? "/organizations/{$organization->id}/sites/{$site->id}" : "/sites/{$site->id}";
        $response = $this->post("{$path}/environments/{$environment->id}/refresh");
        if ($persistentLock) {
            $response->assertStatus(500);
            $this->assertInstanceOf(DeadlockException::class, $response->exception);
        } else {
            $response->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->assertSame($persistentLock ? 3 : 2, $attempts);
        $this->assertSame($persistentLock ? 'provisioning' : 'ready', $environment->fresh()->status);
        $this->assertSame($persistentLock ? 0 : 1, $environment->fresh()->status_revision);
        Http::assertSentCount($persistentLock ? 3 : 2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }
}
