<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Demos\Models\DemoCredential;
use MM\Aeris\Demos\Services\DemoCredentials;
use RuntimeException;
use Tests\TestCase;

class DemoSubmissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertSuccessful();
    }

    /**
     * A submission is fenced before credentials can leave the portal.
     *
     * @return void
     */
    public function test_credentials_can_only_begin_one_owned_submission(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $token = ApiToken::issue('Owner', ['demos:write'])['token'];
        $other = ApiToken::issue('Other', ['demos:write'])['token'];
        $credentials = ['username' => 'demo', 'password' => 'private-demo-password', 'url' => 'https://demo.example.test'];
        $service = app(DemoCredentials::class);
        $service->reserve($id, $token, $credentials, now()->addHour());
        try {
            $service->beginSubmission($id, $other);
            $this->fail('Another token cannot start submission.');
        } catch (ModelNotFoundException) {
            $this->assertNull(DemoCredential::findOrFail($id)->submission_started_at);
        }
        $this->assertSame($credentials, $service->beginSubmission($id, $token));
        $this->assertNotNull(DemoCredential::findOrFail($id)->submission_started_at);
        try {
            $service->beginSubmission($id, $token);
            $this->fail('A password-bearing request cannot be retried.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $service->markReady($id, now()->addHour());
        $this->assertSame($credentials, $service->claim($id, $token));
    }

    /**
     * An enclosing transaction must not roll back a submitted-worker fence.
     *
     * @return void
     */
    public function test_submission_refuses_an_outer_transaction(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $token = ApiToken::issue('Owner', ['demos:write'])['token'];
        $service = app(DemoCredentials::class);
        $service->reserve($id, $token,
            ['username' => 'demo', 'password' => 'private-demo-password', 'url' => 'https://demo.example.test'], now()->addHour());
        try {
            DB::transaction(fn () => $service->beginSubmission($id, $token));
            $this->fail('Submission must not be nested in an outer transaction.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('independent transaction', $exception->getMessage());
        }
        $this->assertNull(DemoCredential::findOrFail($id)->submission_started_at);
    }
}
