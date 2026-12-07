<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Demos\Models\DemoCredential;
use MM\Aeris\Demos\Services\DemoCredentials;
use MM\Aeris\Organizations\Models\Organization;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DemoCredentialsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Credentials are encrypted, available only after readiness, and erased on claim.
     *
     * @return void
     */
    public function test_credentials_are_owned_ready_and_delivered_once(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $token = ApiToken::issue('Demo', ['demos:write'])['token'];
        $other = ApiToken::issue('Other', ['demos:write'])['token'];
        $credentials = ['username' => 'demo', 'password' => 'private-demo-password', 'url' => 'https://demo.example.test'];
        $service = app(DemoCredentials::class);
        $service->reserve($id, $token, $credentials, now()->addHours(2));
        $stored = DB::table('demo_credentials')->where('demo_id', $id)->first();
        $this->assertStringNotContainsString($credentials['password'], $stored->ciphertext);
        $this->assertArrayNotHasKey('ciphertext', DemoCredential::findOrFail($id)->toArray());
        try {
            $service->claim($id, $token);
            $this->fail('Credentials must not be claimable before readiness.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $expiry = now()->addHour();
        $service->markReady($id, $expiry);
        $service->markReady($id, $expiry);
        try {
            $service->claim($id, $other);
            $this->fail('Other tokens must not claim credentials.');
        } catch (ModelNotFoundException) {
            $this->assertNotNull(DemoCredential::findOrFail($id)->ciphertext);
        }
        $this->assertSame($credentials, $service->claim($id, $token));
        $this->assertNull(DemoCredential::findOrFail($id)->ciphertext);
        try {
            $service->claim($id, $token);
            $this->fail('Credentials must not be delivered twice.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    /**
     * Expired requests and revoked owners cannot deliver credentials.
     *
     * @return void
     */
    public function test_expired_and_revoked_credentials_cannot_be_claimed(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $token = ApiToken::issue('Demo', ['demos:write'])['token'];
        $service = app(DemoCredentials::class);
        $credentials = ['username' => 'demo', 'password' => 'private-demo-password', 'url' => 'https://demo.example.test'];
        $service->reserve($id, $token, $credentials, now()->addHours(2));
        $service->markReady($id, now()->addMinute());
        $this->travel(2)->minutes();
        try {
            $service->claim($id, $token);
            $this->fail('Expired credentials must not be returned.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertSame(1, $service->purgeExpired());
        $service->reserve($id, $token, $credentials, now()->addHours(2));
        $token->deleteOrFail();
        $this->assertDatabaseMissing('demo_credentials', ['demo_id' => $id]);
    }

    /**
     * Only explicitly authorized portal-wide tokens may own demo credentials.
     *
     * @return void
     */
    public function test_demo_ability_cannot_be_granted_to_an_organization_token(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        try {
            ApiToken::issue('Organization', ['demos:write'], $organization->id);
            $this->fail('Organization tokens cannot hold demo permission.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
        $token = ApiToken::issue('No demo access', ['sites:write'])['token'];
        $this->expectException(HttpException::class);
        app(DemoCredentials::class)->reserve('12345678-1234-4234-8234-123456789abc', $token,
            ['username' => 'demo', 'password' => 'private-demo-password', 'url' => 'https://demo.example.test'], now()->addHour());
    }

    /**
     * A timed-out provisioning attempt cannot make old credentials available.
     *
     * @return void
     */
    public function test_expired_provisioning_cannot_publish_credentials(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $token = ApiToken::issue('Demo', ['demos:write'])['token'];
        $service = app(DemoCredentials::class);
        $service->reserve($id, $token,
            ['username' => 'demo', 'password' => 'private-demo-password', 'url' => 'https://demo.example.test'], now()->addMinute());
        $this->travel(2)->minutes();
        try {
            $service->markReady($id, now()->addHour());
            $this->fail('A timed-out request must not become claimable.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertNull(DemoCredential::findOrFail($id)->available_at);
    }

    /**
     * The scheduler removes expired encrypted credentials without deleting active ones.
     *
     * @return void
     */
    public function test_expired_credentials_are_removed_by_the_scheduler(): void
    {
        $token = ApiToken::issue('Demo', ['demos:write'])['token'];
        $service = app(DemoCredentials::class);
        $credentials = ['username' => 'demo', 'password' => 'private-demo-password', 'url' => 'https://demo.example.test'];
        $expired = '12345678-1234-4234-8234-123456789abc';
        $active = '12345678-1234-4234-8234-123456789abd';
        $service->reserve($expired, $token, $credentials, now()->addMinute());
        $service->reserve($active, $token, $credentials, now()->addHour());
        $this->travel(2)->minutes();
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'aeris-demo-credentials-purge');
        $this->assertNotNull($event);
        $event->run(app());
        $this->assertDatabaseMissing('demo_credentials', ['demo_id' => $expired]);
        $this->assertDatabaseHas('demo_credentials', ['demo_id' => $active]);
    }
}
