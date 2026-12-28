<?php

namespace Tests\Feature;

use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\BackupLocations;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Support\Copy;
use Mockery;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CloudflareR2StorageTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Configure private API responses without contacting Cloudflare.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * Preserve the default, credentials and other services when managing multiple buckets.
     *
     * @return void
     */
    public function test_multiple_verified_buckets_preserve_legacy_default_and_service_states(): void
    {
        $this->setUpPortalAuthentication();
        $this->signInManager();
        $this->fakeWorkerCapacity();
        config(['services.aeris_worker.local_portal_enabled' => true, 'services.aeris_worker.url' => 'http://127.0.0.1:8081']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->privateBuckets();
        $disconnectedPage = $this->get('/integrations/cloudflare')->assertOk();
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($disconnectedPage->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $this->assertSame(1, (new \DOMXPath($document))->query("//button[@disabled and normalize-space(.) = 'Add Bucket']")->length);
        $record = Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32), 'domains_enabled' => false,
                'storage_enabled' => false, 'customer_email_enabled' => true],
        ]);
        $this->partialMock(CloudflareR2Storage::class, function ($mock): void {
            $mock->shouldReceive('testConnection')->twice()->andReturnNull();
            $mock->shouldReceive('testConnection')->once()->andThrow(new CloudflareOperationException('Probe failed.'));
        });
        $data = ['service' => 'storage', 'operation' => 'test', 'r2_bucket' => 'first-bucket',
            'r2_access_key_id' => 'first-key', 'r2_secret_access_key' => 'first-secret'];
        $this->from('/integrations/cloudflare')->put('/integrations/cloudflare', $data)->assertRedirect('/integrations/cloudflare')->assertSessionHasNoErrors()->assertSessionHas('status');
        $record->refresh();
        $firstId = $record->settings['r2_profile_id'];
        $first = 'aeris-r2:'.$firstId;
        $this->put('/integrations/cloudflare', ['service' => 'storage', 'storage_enabled' => '1'])
            ->assertSessionHasNoErrors();
        $record->refresh();
        $settings = $record->settings;
        unset($settings['r2_profiles'][$firstId]['verified']);
        $record->update(['settings' => $settings]);
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris', 'default_backup_location' => $first]);

        $secondData = array_replace($data, ['r2_bucket' => 'second-bucket', 'r2_access_key_id' => 'second-key',
            'r2_secret_access_key' => 'second-secret']);
        $this->put('/integrations/cloudflare', $secondData)->assertSessionHasNoErrors();
        $record->refresh();
        $second = 'aeris-r2:'.$record->settings['r2_profile_id'];
        $service = app(BackupLocations::class);
        $this->assertSame($first, $service->defaultLocation());
        $this->assertSame(['aeris' => 'Local storage', $first => 'Cloudflare R2 (first-bucket)', $second => 'Cloudflare R2 (second-bucket)'], $service->available());
        $this->assertSame('first-secret', $record->credentials['r2_profiles'][$firstId]['secret_access_key']);
        $this->assertTrue($record->settings['customer_email_enabled']);
        $page = $this->get('/integrations/cloudflare')->assertOk()->assertSee('first-bucket')->assertSee('second-bucket')
            ->assertDontSee('first-secret')->assertDontSee('second-secret');
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($page->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);
        $card = $xpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' cloudflare-integration ')]/div[contains(concat(' ', normalize-space(@class), ' '), ' cloudflare-settings-card ')][.//h2[contains(., 'Backup storage')]]")->item(0);
        $this->assertNotNull($card);
        $this->assertSame(1, $xpath->query(".//table[contains(concat(' ', normalize-space(@class), ' '), ' data-table ')]", $card)->length);
        $this->assertStringContainsString('first-bucket', $xpath->query('.//table', $card)->item(0)->textContent);
        $this->assertStringContainsString('second-bucket', $xpath->query('.//table', $card)->item(0)->textContent);
        $this->assertSame(1, $xpath->query(".//button[normalize-space(.) = 'Add Bucket']", $card)->length);
        $dialog = $xpath->query(".//dialog[@aria-labelledby='add-r2-bucket-heading']", $card)->item(0);
        $this->assertNotNull($dialog);
        $this->assertStringContainsString('if (false)', $dialog->getAttribute('x-init'));
        $this->assertSame(1, $xpath->query(".//form[@method='post']//input[@name='service' and @value='storage']", $dialog)->length);
        $this->assertSame(1, $xpath->query(".//form[@method='post']//input[@name='operation' and @value='test']", $dialog)->length);
        $this->assertSame(1, $xpath->query(".//dialog[@aria-labelledby='add-r2-bucket-heading']//input[@name='r2_bucket']", $card)->length);
        $this->assertSame(1, $xpath->query(".//dialog[@aria-labelledby='add-r2-bucket-heading']//input[@name='r2_access_key_id' and @type='password']", $card)->length);
        $this->assertSame(1, $xpath->query(".//dialog[@aria-labelledby='add-r2-bucket-heading']//input[@name='r2_secret_access_key' and @type='password']", $card)->length);

        $this->from('/integrations/cloudflare')->put('/integrations/cloudflare', array_replace($secondData, ['r2_secret_access_key' => 'new-secret']))
            ->assertSessionHasErrors('r2_bucket');
        $failedPage = $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee('value="second-bucket"', false)->assertSee('Probe failed.')
            ->assertDontSee('new-secret');
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($failedPage->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $dialog = (new \DOMXPath($document))->query("//dialog[@aria-labelledby='add-r2-bucket-heading']")->item(0);
        $this->assertNotNull($dialog);
        $this->assertStringContainsString('if (true)', $dialog->getAttribute('x-init'));
        $this->assertStringContainsString('Probe failed.', $dialog->textContent);
        $this->assertSame('second-secret', $record->fresh()->credentials['r2_profiles'][$record->settings['r2_profile_id']]['secret_access_key']);
        $this->assertSame($first, $service->defaultLocation());
        $legacy = Site::create(['application' => 'meros', 'slug' => 'legacy-site', 'title' => 'Legacy site']);
        $this->put('/integrations/cloudflare', ['service' => 'storage', 'storage_enabled' => '0'])
            ->assertSessionHasErrors(['r2_bucket' => Copy::text('messages.integrations.management.r2-default-location')]);
        $this->assertNull($legacy->fresh()->backup_location);
        $this->put('/settings/backups/location', ['default_backup_location' => $second])->assertSessionHasNoErrors();
        $this->assertSame($second, $service->defaultLocation());
        $this->assertSame($first, $legacy->fresh()->backup_location);
        $this->put('/settings/backups/location', ['default_backup_location' => 'aeris'])->assertSessionHasNoErrors();
        $this->assertSame('aeris', $service->defaultLocation());
        $site = Site::create(['application' => 'meros', 'slug' => 'assigned-site', 'title' => 'Assigned site']);
        DB::table('sites')->where('id', $site->id)->update(['backup_location' => $first]);
        $this->put('/integrations/cloudflare', ['service' => 'storage', 'storage_enabled' => '0'])
            ->assertSessionHasErrors(['r2_bucket' => 'Sites still use Cloudflare R2 as their backup location. Change their locations before disabling R2 storage.']);
        $this->assertTrue($record->fresh()->settings['storage_enabled']);
        DB::table('sites')->where('id', $site->id)->update(['backup_location' => 'aeris']);
        DB::table('sites')->where('id', $legacy->id)->update(['backup_location' => 'aeris']);
        $this->put('/integrations/cloudflare', ['service' => 'storage', 'storage_enabled' => '0'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['aeris' => 'Local storage'], $service->available());
        $this->assertFalse($record->fresh()->enabled);
        $this->assertTrue($record->fresh()->settings['customer_email_enabled']);
    }

    /**
     * Exclude unverified or incomplete profiles and reject an unavailable default.
     *
     * @return void
     */
    public function test_locations_exclude_unverified_or_incomplete_profiles_and_reject_invalid_defaults(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'private-bucket', 'r2_access_key_id' => 'key', 'r2_secret_access_key' => 'secret']);
        $integration->settings = array_replace($integration->settings, ['connected' => true]);
        $integration->saveOrFail();
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris',
            'default_backup_location' => 'aeris-r2:'.$integration->settings['r2_profile_id']]);
        $locations = app(BackupLocations::class);
        $this->assertSame([], $service->locations());
        try {
            $locations->defaultLocation();
            $this->fail('An unverified default must fail closed.');
        } catch (RuntimeException) {
            $this->assertSame(['aeris' => 'Local storage'], $locations->available());
        }
        $this->markVerified($integration);
        $integration->saveOrFail();
        $this->assertCount(1, $service->locations());
        $credentials = $integration->credentials;
        unset($credentials['r2_profiles'][$integration->settings['r2_profile_id']]['management_token']);
        $integration->credentials = $credentials;
        $integration->saveOrFail();
        $this->assertSame([], $service->locations());
        $this->expectException(RuntimeException::class);
        $locations->defaultLocation();
    }

    /**
     * Disconnected and cleanup-pending integrations cannot offer new R2 locations.
     *
     * @return void
     */
    public function test_r2_locations_are_unavailable_while_disconnected_or_cleanup_is_pending(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'old-bucket', 'r2_access_key_id' => 'key', 'r2_secret_access_key' => 'secret']);
        $this->markVerified($integration);
        $integration->settings = array_replace($integration->settings, ['connected' => true]);
        $integration->saveOrFail();
        $handle = 'aeris-r2:'.$integration->settings['r2_profile_id'];
        $locations = app(BackupLocations::class);
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris', 'default_backup_location' => $handle]);
        $this->assertSame($handle, $locations->defaultLocation());
        $configs = [];
        $this->mockBuiltDisk($configs);
        foreach ([
            ['connected' => false, 'cleanup_pending' => false],
            ['connected' => true, 'cleanup_pending' => true],
        ] as $state) {
            $integration->settings = array_replace($integration->settings, $state);
            $integration->saveOrFail();
            PortalSetting::current()->forceFill(['default_backup_location' => $handle])->saveOrFail();
            $this->assertSame(['aeris' => 'Local storage'], $locations->available());
            try {
                $locations->defaultLocation();
                $this->fail('An unavailable R2 default must fail closed.');
            } catch (RuntimeException) {
                $this->assertSame('Cloudflare R2 (old-bucket)', $service->locationLabel($handle));
            }
            $service->disk($handle);
            PortalSetting::current()->forceFill(['default_backup_location' => null])->saveOrFail();
            $this->assertSame('aeris', $locations->defaultLocation());
        }
        $this->assertCount(2, $configs);
    }

    /**
     * Label historical profiles without requiring enabled storage or credentials.
     *
     * @return void
     */
    public function test_recorded_location_labels_work_without_enabled_storage_or_credentials(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'old-bucket', 'r2_access_key_id' => 'key', 'r2_secret_access_key' => 'secret']);
        $handle = 'aeris-r2:'.$integration->settings['r2_profile_id'];
        $settings = $integration->settings;
        $settings['storage_enabled'] = false;
        $integration->settings = $settings;
        $integration->credentials = [];
        $integration->enabled = false;
        $integration->saveOrFail();
        $this->assertSame('Aeris', $service->locationLabel('aeris'));
        $this->assertSame('Cloudflare R2 (old-bucket)', $service->locationLabel($handle));
        $this->assertSame('Cloudflare R2 (profile unavailable)', $service->locationLabel('aeris-r2:'.str_repeat('f', 64)));
        $this->assertSame('Cloudflare R2 (profile unavailable)', $service->locationLabel('aeris-r2:invalid'));
        $settings['r2_profiles'][$settings['r2_profile_id']]['bucket'] = 'other-bucket';
        $integration->update(['settings' => $settings]);
        $this->assertSame('Cloudflare R2 (profile unavailable)', $service->locationLabel($handle));
        $this->expectException(RuntimeException::class);
        $service->disk($handle);
    }

    /**
     * Preserve immutable account and bucket references and rotate only matching credentials.
     *
     * @return void
     */
    public function test_profiles_survive_selection_changes_disabling_and_key_rotation(): void
    {
        $service = app(CloudflareR2Storage::class);
        $this->privateBuckets();
        $integration = $this->integration();
        $first = ['storage_enabled' => true, 'r2_bucket' => 'first-bucket',
            'r2_access_key_id' => 'first-key', 'r2_secret_access_key' => 'first-secret'];
        $service->configure($integration, $first);
        $this->markVerified($integration);
        $integration->saveOrFail();
        $firstId = $integration->settings['r2_profile_id'];
        $firstHandle = 'aeris-r2:'.$firstId;
        $this->assertSame('aeris-r2:'.$firstId, $firstHandle);
        $this->assertStringNotContainsString('first-secret', $integration->getRawOriginal('credentials'));

        $settings = $integration->settings;
        $settings['account_id'] = str_repeat('b', 32);
        $integration->settings = $settings;
        $integration->credentials = array_merge($integration->credentials, ['write_token' => 'second-management']);
        $second = array_replace($first, ['r2_bucket' => 'second-bucket', 'r2_access_key_id' => 'second-key',
            'r2_secret_access_key' => 'second-secret']);
        $service->configure($integration, $second);
        $this->markVerified($integration);
        $integration->saveOrFail();
        $secondHandle = 'aeris-r2:'.$integration->settings['r2_profile_id'];
        $this->assertNotSame($firstHandle, $secondHandle);
        $this->assertSame('first-secret', $integration->credentials['r2_profiles'][$firstId]['secret_access_key']);
        $this->assertSame('read-token', $integration->credentials['r2_profiles'][$firstId]['management_token']);

        $settings = $integration->settings;
        $settings['account_id'] = str_repeat('a', 32);
        $integration->settings = $settings;
        $service->configure($integration, array_replace($first, ['r2_access_key_id' => 'rotated-key', 'r2_secret_access_key' => 'rotated-secret']));
        $integration->saveOrFail();
        $this->assertSame($firstId, $integration->settings['r2_profile_id']);
        $integration->settings = array_replace($integration->settings, ['connected' => true]);
        $integration->saveOrFail();
        $this->assertSame([$secondHandle], array_keys($service->locations()));
        $integration->update(['enabled' => false]);
        $this->assertSame([], $service->locations());
        $service->configure($integration, ['storage_enabled' => false]);
        $integration->saveOrFail();
        $this->assertSame([], $service->locations());

        $configs = [];
        $this->mockBuiltDisk($configs);
        $service->disk($firstHandle);
        $service->disk($secondHandle);
        $this->assertSame('https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com', $configs[0]['endpoint']);
        $this->assertSame('first-bucket', $configs[0]['bucket']);
        $this->assertSame('rotated-secret', $configs[0]['secret']);
        $this->assertSame('second-bucket', $configs[1]['bucket']);
        $this->assertSame('second-secret', $configs[1]['secret']);
        $this->assertTrue($configs[0]['stream_reads']);
        $this->assertSame('private', $configs[0]['visibility']);
        $this->assertSame('auto', $configs[0]['region']);
        $this->assertSame('when_required', $configs[0]['request_checksum_calculation']);
    }

    /**
     * Keep legacy updates intact and reject invalid selection without a local fallback.
     *
     * @return void
     */
    public function test_invalid_or_missing_storage_configuration_never_falls_back(): void
    {
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $before = $integration->settings;
        $service->configure($integration, ['r2_bucket' => 'ignored-bucket']);
        $this->assertSame($before, $integration->settings);
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris', 'default_backup_location' => 'aeris-r2:'.str_repeat('a', 64)]);
        try {
            $service->configure($integration, ['storage_enabled' => false]);
            $this->fail('Disabling R2 while it is the default must be rejected.');
        } catch (CloudflareOperationException $exception) {
            $this->assertSame(Copy::text('messages.integrations.management.r2-default-location'), $exception->getMessage());
        }
        $this->assertSame($before, $integration->settings);
        $this->expectException(RuntimeException::class);
        app(BackupLocations::class)->defaultLocation();
    }

    /**
     * Reject a profile whose original account or bucket was tampered with.
     *
     * @return void
     */
    public function test_recorded_profile_cannot_be_retargeted(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'first-bucket', 'r2_access_key_id' => 'access', 'r2_secret_access_key' => 'secret']);
        $id = $integration->settings['r2_profile_id'];
        $settings = $integration->settings;
        $settings['r2_profiles'][$id]['bucket'] = 'another-bucket';
        $integration->settings = $settings;
        $integration->saveOrFail();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('profile was changed');
        $service->disk('aeris-r2:'.$id);
    }

    /**
     * Preserve named Laravel disks and reject ambiguous reserved-handle collisions.
     *
     * @return void
     */
    public function test_named_disks_are_not_reinterpreted_as_native_r2(): void
    {
        $name = 'aeris-r2:existing';
        $disk = Storage::fake($name);
        config(['filesystems.disks.'.$name => ['driver' => 'local']]);
        $body = 'legacy named disk';
        $backup = SiteBackup::create(['worker_site_slug' => 'example', 'site_slug' => 'example',
            'environment' => 'development', 'state' => 'ready', 'size' => strlen($body), 'sha256' => hash('sha256', $body),
            'storage_disk' => $name]);
        $disk->put('site-backups/'.$backup->id.'.tar.gz', $body);
        $stream = app(SiteBackups::class)->openVerified($backup);
        $this->assertSame($body, stream_get_contents($stream));
        fclose($stream);
        app(SiteBackups::class)->delete($backup);
        $this->assertModelMissing($backup);

        $collision = 'aeris-r2:'.str_repeat('a', 64);
        config(['filesystems.disks.'.$collision => ['driver' => 'local']]);
        $backup = SiteBackup::create(['worker_site_slug' => 'example', 'site_slug' => 'example',
            'environment' => 'development', 'state' => 'ready', 'size' => strlen($body), 'sha256' => hash('sha256', $body),
            'storage_disk' => $collision]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('conflicts with a reserved');
        app(SiteBackups::class)->openVerified($backup);
    }

    /**
     * Reject public and unconfirmed bucket access before committing configuration.
     *
     * @return void
     */
    public function test_public_or_unconfirmed_bucket_cannot_be_selected(): void
    {
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        foreach ([
            ['managed' => ['enabled' => true], 'custom' => ['domains' => []]],
            ['managed' => ['enabled' => false], 'custom' => ['domains' => [['enabled' => true]]]],
            ['managed' => [], 'custom' => ['domains' => []]],
        ] as $status) {
            Http::swap(new Factory);
            Http::fake(fn ($request) => Http::response(['success' => true,
                'result' => match (true) {
                    str_ends_with($request->url(), '/managed') => $status['managed'],
                    str_ends_with($request->url(), '/custom') => $status['custom'],
                    default => ['name' => 'private-bucket'],
                }]));
            try {
                $service->configure($integration, ['storage_enabled' => true,
                    'r2_bucket' => 'private-bucket', 'r2_access_key_id' => 'access', 'r2_secret_access_key' => 'secret']);
                $this->fail('Public or ambiguous buckets must be rejected.');
            } catch (CloudflareOperationException $exception) {
                $this->assertStringContainsString('bucket', strtolower($exception->getMessage()));
            }
            $this->assertArrayNotHasKey('r2_profiles', $integration->settings);
        }
    }

    /**
     * Create only the explicitly named bucket and sanitize uncertain outcomes.
     *
     * @return void
     */
    public function test_bucket_creation_is_account_scoped_and_timeout_is_sanitized(): void
    {
        $integration = $this->integration();
        Http::fake(function ($request) {
            if ($request->method() === 'POST') {
                if (! $request->hasHeader('Authorization', 'Bearer management-token')) {
                    return Http::response(['success' => false], 403);
                }

                return Http::response(['success' => true, 'result' => ['name' => 'my-backups']]);
            }
            if (! $request->hasHeader('Authorization', 'Bearer read-token')) {
                return Http::response(['success' => false], 403);
            }

            return Http::response(['success' => true,
                'result' => match (true) {
                    str_ends_with($request->url(), '/managed') => ['enabled' => false],
                    str_ends_with($request->url(), '/custom') => ['domains' => []],
                    default => ['name' => 'first-bucket'],
                }]);
        });
        app(CloudflareR2Storage::class)->createBucket($integration, ['r2_bucket' => 'my-backups']);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/'.str_repeat('a', 32).'/r2/buckets'
            && $request['name'] === 'my-backups' && $request->hasHeader('Authorization', 'Bearer management-token'));
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_ends_with($request->url(), '/domains/managed') && $request->hasHeader('Authorization', 'Bearer read-token'));
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_ends_with($request->url(), '/domains/custom') && $request->hasHeader('Authorization', 'Bearer read-token'));
        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('provider-secret'));
        try {
            app(CloudflareR2Storage::class)->createBucket($integration, ['r2_bucket' => 'my-backups']);
            $this->fail('Unconfirmed bucket creation must fail.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('may have been created', $exception->getMessage());
            $this->assertStringNotContainsString('provider-secret', $exception->getMessage());
        }
    }

    /**
     * Never create a bucket when the lookup is denied, ambiguous or unreachable.
     *
     * @return void
     */
    public function test_bucket_lookup_failures_do_not_trigger_creation(): void
    {
        foreach ([
            fn () => Http::response(['success' => false, 'errors' => [['code' => 10006]]], 403),
            fn () => Http::response(['success' => false, 'errors' => [['code' => 7003]]], 404),
            fn () => Http::response('<html>Not found</html>', 404),
            fn () => Http::response(['success' => false], 500),
            fn () => Http::response(['success' => true, 'result' => ['name' => 'different-bucket']]),
            fn () => throw new ConnectionException('private-network-diagnostic'),
        ] as $response) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake($response);
            $integration = $this->integration();
            try {
                app(CloudflareR2Storage::class)->configure($integration, [
                    'storage_enabled' => true, 'r2_bucket' => 'private-bucket',
                    'r2_access_key_id' => 'access', 'r2_secret_access_key' => 'secret',
                ]);
                $this->fail('An unconfirmed bucket lookup must not allow configuration.');
            } catch (CloudflareOperationException $exception) {
                $this->assertStringNotContainsString('private-network-diagnostic', $exception->getMessage());
            }
            Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
            $this->assertArrayNotHasKey('r2_profiles', $integration->settings);
        }
    }

    /**
     * Use the original account's read credential for later privacy checks.
     *
     * @return void
     */
    public function test_historical_profile_privacy_checks_use_its_saved_read_token(): void
    {
        Http::fake(function ($request) {
            if (! $request->hasHeader('Authorization', 'Bearer read-token')) {
                return Http::response(['success' => false], 403);
            }

            return Http::response(['success' => true,
                'result' => match (true) {
                    str_ends_with($request->url(), '/managed') => ['enabled' => false],
                    str_ends_with($request->url(), '/custom') => ['domains' => []],
                    default => ['name' => 'first-bucket'],
                }]);
        });
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'first-bucket', 'r2_access_key_id' => 'first-key', 'r2_secret_access_key' => 'first-secret']);
        $integration->saveOrFail();
        $handle = 'aeris-r2:'.$integration->settings['r2_profile_id'];
        $integration->credentials = array_replace($integration->credentials,
            ['token' => 'different-account-read', 'write_token' => 'different-account-write']);
        $integration->saveOrFail();
        $service->assertPrivate($handle);
        Http::assertSentCount(5);
        Http::assertNotSent(fn ($request) => ! $request->hasHeader('Authorization', 'Bearer read-token'));
    }

    /**
     * Fall back to the other credential only when the preferred token is missing.
     *
     * @return void
     */
    public function test_r2_management_uses_the_other_token_when_one_is_missing(): void
    {
        $api = app(CloudflareApi::class);
        $integration = $this->integration();
        $integration->credentials = ['write_token' => 'write-only'];
        $this->assertSame('write-only', $api->r2ManagementToken($integration));
        $integration->credentials = ['token' => 'read-only', 'write_token' => ''];
        $this->assertSame('read-only', $api->r2ManagementToken($integration, true));
    }

    /**
     * R2 enablement cannot enable domain routing or tunnel mutations.
     *
     * @return void
     */
    public function test_storage_only_integration_does_not_enable_domains(): void
    {
        $integration = $this->integration();
        $integration->enabled = true;
        $integration->settings = array_merge($integration->settings, ['domains_enabled' => false, 'automatic_domains' => true]);
        $integration->saveOrFail();
        $api = app(CloudflareApi::class);
        $this->assertFalse($api->automaticDomains());
        $this->assertFalse($api->provisioningEnabled());
        $this->expectException(CloudflareOperationException::class);
        $api->setting('account_id');
    }

    /**
     * Bind a sync snapshot to its original R2 profile despite later changes.
     *
     * @return void
     */
    public function test_sync_reservation_keeps_its_original_profile_when_selection_changes(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'first-bucket', 'r2_access_key_id' => 'first-key', 'r2_secret_access_key' => 'first-secret']);
        $this->markVerified($integration);
        $integration->settings = array_replace($integration->settings, ['connected' => true]);
        $integration->saveOrFail();
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris',
            'default_backup_location' => 'aeris-r2:'.$integration->settings['r2_profile_id']]);
        $configs = [];
        $this->mockBuiltDisk($configs);
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'queued']);
        $environment = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_action_pending' => 'sync:'.$run->id, 'status' => 'ready']);
        $backup = app(SiteBackups::class)->reserveForSync($environment, $run);
        $handle = $backup->storage_disk;
        $this->assertSame('aeris-r2:'.$integration->settings['r2_profile_id'], $handle);
        $site->update(['backup_location' => 'aeris']);
        PortalSetting::current()->forceFill(['default_backup_location' => null])->saveOrFail();
        $service->configure($integration, ['storage_enabled' => false]);
        $integration->saveOrFail();
        $this->assertSame($handle, $backup->fresh()->storage_disk);
        $service->disk($handle);
        $this->assertSame('first-bucket', $configs[count($configs) - 1]['bucket']);
    }

    /**
     * Exercise write, stream read and deletion of a unique private test object.
     *
     * @return void
     */
    public function test_storage_connection_verifies_and_deletes_its_probe(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'private-bucket', 'r2_access_key_id' => str_repeat('c', 32), 'r2_secret_access_key' => str_repeat('d', 64)]);
        $disk = $this->probeDisk(true);
        Storage::shouldReceive('build')->once()->andReturn($disk);
        $service->testConnection($integration);
        $this->assertTrue(true);
    }

    /**
     * Report a test object that cannot be confirmed deleted.
     *
     * @return void
     */
    public function test_storage_connection_reports_unconfirmed_probe_cleanup(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'private-bucket', 'r2_access_key_id' => str_repeat('c', 32), 'r2_secret_access_key' => str_repeat('d', 64)]);
        Storage::shouldReceive('build')->once()->andReturn($this->probeDisk(false));
        $this->expectException(CloudflareOperationException::class);
        $this->expectExceptionMessage('cleanup could not be confirmed');
        $service->testConnection($integration);
    }

    /**
     * Reject misplaced token values before attempting any remote verification.
     *
     * @return void
     */
    public function test_probe_rejects_malformed_access_keys_before_remote_requests(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'private-bucket', 'r2_access_key_id' => str_repeat('c', 32), 'r2_secret_access_key' => str_repeat('d', 64)]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Storage::shouldReceive('build')->never();
        foreach ([
            ['token-value', str_repeat('d', 64), 'Access Key ID'],
            [str_repeat('c', 32), 'token-value', 'Secret Access Key'],
            [str_repeat('x', 32), str_repeat('d', 64), 'Access Key ID'],
            [str_repeat('c', 32), str_repeat('x', 64), 'Secret Access Key'],
        ] as [$key, $secret, $field]) {
            $candidate = clone $integration;
            $credentials = $candidate->credentials;
            $id = $candidate->settings['r2_profile_id'];
            $credentials['r2_profiles'][$id]['access_key_id'] = $key;
            $credentials['r2_profiles'][$id]['secret_access_key'] = $secret;
            $candidate->credentials = $credentials;
            try {
                $service->testConnection($candidate);
                $this->fail('Malformed R2 credentials must be rejected.');
            } catch (CloudflareOperationException $exception) {
                $this->assertStringContainsString($field.' must contain', $exception->getMessage());
                $this->assertStringContainsString('not Token Value', $exception->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    /**
     * Verify deletion with an object HEAD, without requiring a directory listing.
     *
     * @return void
     */
    public function test_real_s3_probe_checks_only_the_deleted_object(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'private-bucket', 'r2_access_key_id' => str_repeat('c', 32), 'r2_secret_access_key' => str_repeat('d', 64)]);
        $integration->saveOrFail();
        $commands = [];
        $contents = null;
        $deleted = false;
        $disk = $service->disk('aeris-r2:'.$integration->settings['r2_profile_id']);
        $disk->getClient()->getHandlerList()->setHandler(function ($command) use (&$commands, &$contents, &$deleted) {
            $name = $command->getName();
            $commands[] = $name;
            if ($name === 'PutObject') {
                $this->assertFalse(isset($command['ACL']));
                $contents = (string) $command['Body'];
            } elseif ($name === 'GetObject') {
                return Create::promiseFor(new Result(['Body' => Utils::streamFor($contents)]));
            } elseif ($name === 'DeleteObject') {
                $deleted = true;
            } elseif ($name === 'HeadObject' && $deleted) {
                return Create::rejectionFor(new S3Exception('Not found', $command, ['response' => new Response(404)]));
            } else {
                throw new RuntimeException('Unexpected S3 command: '.$name);
            }

            return Create::promiseFor(new Result(['ETag' => '"probe"']));
        });
        Storage::shouldReceive('build')->once()->andReturn($disk);

        $service->testConnection($integration);

        $this->assertSame(['PutObject', 'GetObject', 'DeleteObject', 'HeadObject'], $commands);
    }

    /**
     * Preserve the original upload error when cleanup is also denied, without leaking secrets.
     *
     * @return void
     */
    public function test_probe_reports_sanitized_upload_and_cleanup_errors(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'private-bucket', 'r2_access_key_id' => str_repeat('c', 32), 'r2_secret_access_key' => str_repeat('d', 64)]);
        $integration->saveOrFail();
        $disk = $service->disk('aeris-r2:'.$integration->settings['r2_profile_id']);
        $disk->getClient()->getHandlerList()->setHandler(function ($command) {
            return Create::rejectionFor(new S3Exception('signed-url-and-secret', $command, [
                'response' => new Response(403),
                'code' => $command->getName() === 'PutObject' ? 'SignatureDoesNotMatch' : 'AccessDenied',
            ]));
        });
        Storage::shouldReceive('build')->once()->andReturn($disk);
        try {
            $service->testConnection($integration);
            $this->fail('A failed upload and cleanup must be rejected.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('R2 upload failed. HTTP 403. S3 error: SignatureDoesNotMatch.', $exception->getMessage());
            $this->assertStringContainsString('cleanup could not be confirmed (delete). HTTP 403. S3 error: AccessDenied.', $exception->getMessage());
            $this->assertStringNotContainsString('signed-url-and-secret', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    /**
     * Restore and delete retained R2 backups while current storage is disabled.
     *
     * @return void
     */
    public function test_retained_r2_backup_reads_and_deletes_after_storage_is_disabled(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'private-bucket', 'r2_access_key_id' => 'access', 'r2_secret_access_key' => 'secret']);
        $this->markVerified($integration);
        $integration->saveOrFail();
        $handle = 'aeris-r2:'.$integration->settings['r2_profile_id'];
        $service->configure($integration, ['storage_enabled' => false]);
        $integration->saveOrFail();
        $body = 'archived bytes';
        $backup = SiteBackup::create(['worker_site_slug' => 'example', 'site_slug' => 'example',
            'environment' => 'development', 'state' => 'ready', 'size' => strlen($body), 'sha256' => hash('sha256', $body),
            'storage_disk' => $handle]);
        $disk = $this->probeDisk(true, $body);
        $disk->shouldReceive('exists')->andReturn(true, false);
        Storage::shouldReceive('build')->twice()->andReturn($disk);
        $stream = app(SiteBackups::class)->openVerified($backup->fresh());
        $this->assertSame($body, stream_get_contents($stream));
        fclose($stream);
        app(SiteBackups::class)->delete($backup);
        $this->assertModelMissing($backup);
    }

    /**
     * Exercise real SDK request construction for regular and multipart R2 uploads.
     *
     * @return void
     */
    public function test_real_s3_adapter_omits_acl_on_private_archive_uploads(): void
    {
        $this->privateBuckets();
        $service = app(CloudflareR2Storage::class);
        $integration = $this->integration();
        $service->configure($integration, ['storage_enabled' => true,
            'r2_bucket' => 'private-bucket', 'r2_access_key_id' => 'access', 'r2_secret_access_key' => 'secret']);
        $integration->saveOrFail();
        $disk = $service->disk('aeris-r2:'.$integration->settings['r2_profile_id']);
        $requests = [];
        $disk->getClient()->getHandlerList()->setHandler(function ($command, $request) use (&$requests) {
            $requests[] = [$command->getName(), $request->getHeaderLine('x-amz-acl'), $request->getHeaderLine('x-amz-checksum-crc32')];
            $values = match ($command->getName()) {
                'CreateMultipartUpload' => ['UploadId' => 'test-upload'],
                'UploadPart' => ['ETag' => '"test-part"'],
                default => ['ETag' => '"test-object"'],
            };

            return Create::promiseFor(new Result($values));
        });
        $small = fopen('php://memory', 'w+b');
        fwrite($small, 'small backup');
        rewind($small);
        try {
            $this->assertTrue($disk->writeStream('site-backups/1234-abcd.tar.gz', $small, ['visibility' => 'private']));
        } finally {
            fclose($small);
        }
        $path = __DIR__.'/r2-multipart-'.bin2hex(random_bytes(12));
        $large = fopen($path, 'x+b');
        try {
            fseek($large, 17 * 1024 * 1024 - 1);
            fwrite($large, 'x');
            rewind($large);
            $this->assertTrue($disk->writeStream('site-backups/2345-bcde.tar.gz', $large, ['visibility' => 'private']));
        } finally {
            fclose($large);
            unlink($path);
        }
        $this->assertContains(['PutObject', '', ''], $requests);
        $this->assertContains(['CreateMultipartUpload', '', ''], $requests);
    }

    /**
     * Return a domain-disabled integration using an unsaved account and API credential.
     *
     * @return Integration Integration fixture.
     */
    private function integration(): Integration
    {
        return new Integration(['provider' => 'cloudflare', 'enabled' => false,
            'credentials' => ['token' => 'read-token', 'write_token' => 'management-token'],
            'settings' => ['account_id' => str_repeat('a', 32), 'domains_enabled' => false]]);
    }

    /**
     * Mark the current test profile as having passed verification.
     *
     * @param  Integration  $integration  Integration with a configured test profile.
     * @return void
     */
    private function markVerified(Integration $integration): void
    {
        $settings = $integration->settings;
        $settings['r2_profiles'][$settings['r2_profile_id']]['verified'] = true;
        $integration->settings = $settings;
    }

    /**
     * Fake both Cloudflare public-access checks as private.
     *
     * @return void
     */
    private function privateBuckets(): void
    {
        Http::fake(fn ($request) => Http::response(['success' => true,
            'result' => match (true) {
                str_ends_with($request->url(), '/managed') => ['enabled' => false],
                str_ends_with($request->url(), '/custom') => ['domains' => []],
                default => ['name' => basename(parse_url($request->url(), PHP_URL_PATH))],
            }]));
    }

    /**
     * Capture dynamic R2 adapter options without opening a network connection.
     *
     * @param  array<int, array<string, mixed>>  $configs  Receives built options.
     * @return void
     */
    private function mockBuiltDisk(array &$configs): void
    {
        $handlers = Mockery::mock();
        $handlers->shouldReceive('hasMiddleware')->andReturn(true);
        $client = Mockery::mock();
        $client->shouldReceive('getHandlerList')->andReturn($handlers);
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('getClient')->andReturn($client);
        Storage::shouldReceive('build')->andReturnUsing(function ($config) use (&$configs, $disk) {
            $configs[] = $config;

            return $disk;
        });
    }

    /**
     * Build a remote-like probe disk with non-seekable read streams.
     *
     * @param  bool  $delete  Whether deletion succeeds.
     * @param  string|null  $initial  Optional pre-existing archive contents.
     * @return AwsS3V3Adapter Mocked disk.
     */
    private function probeDisk(bool $delete, ?string $initial = null): AwsS3V3Adapter
    {
        $handlers = Mockery::mock();
        $handlers->shouldReceive('hasMiddleware')->andReturn(true);
        $client = Mockery::mock();
        $client->shouldReceive('getHandlerList')->andReturn($handlers);
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('getClient')->andReturn($client);
        $disk->shouldReceive('path')->never();
        $contents = $initial;
        $disk->shouldReceive('writeStream')->andReturnUsing(function ($key, $stream, $options) use (&$contents) {
            $this->assertSame('private', $options['visibility']);
            $contents = stream_get_contents($stream);

            return true;
        });
        $disk->shouldReceive('readStream')->andReturnUsing(function () use (&$contents) {
            [$reader, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            fwrite($writer, $contents);
            fclose($writer);

            return $reader;
        });
        $disk->shouldReceive('delete')->andReturn($delete);
        if ($initial === null) {
            $disk->shouldReceive('fileExists')->andReturn(false);
        }

        return $disk;
    }
}
