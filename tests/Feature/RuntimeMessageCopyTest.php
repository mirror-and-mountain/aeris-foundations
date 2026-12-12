<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\LegacyMessage;
use MM\Aeris\Workers\Services\WorkerReleases;
use Tests\TestCase;

class RuntimeMessageCopyTest extends TestCase
{
    public function test_legacy_errors_use_configured_copy_but_unknown_diagnostics_are_unchanged(): void
    {
        $old = 'Backup monitoring could not confirm the worker outcome. Inspect the worker before retrying.';
        config(['aeris-copy.messages.sites.backups.jobs.backup-monitoring-could-not-confirm-the-worker' => 'Customized backup warning.']);

        $this->assertSame('Customized backup warning.', LegacyMessage::text($old));
        $diagnostic = 'Cloudflare error codes: 10006; HTTP 404.';
        $this->assertSame($diagnostic, LegacyMessage::text($diagnostic));
        $this->assertSame($old.' HTTP 502.', LegacyMessage::text($old.' HTTP 502.'));
    }

    public function test_runtime_copy_preserves_dynamic_provider_status(): void
    {
        config(['aeris-copy.messages.shared.runtime.release-http' => 'Release check failed (HTTP :status).']);
        Http::fake(['api.github.com/*' => Http::response([], 503)]);

        $this->assertSame('Release check failed (HTTP 503).', app(WorkerReleases::class)->tags()['error']);
    }

    public function test_all_legacy_mappings_resolve_to_safe_editable_text(): void
    {
        $keys = (new \ReflectionClass(LegacyMessage::class))->getConstant('KEYS');
        foreach ($keys as $old => $key) {
            $this->assertSame(Copy::text($key), LegacyMessage::text($old));
            $this->assertDoesNotMatchRegularExpression('/contact management|ask management/i', LegacyMessage::text($old));
            if ($key !== 'messages.sites.environments.reconciliation.environment-provisioning-did-not-reach-running-inspect') {
                $this->assertDoesNotMatchRegularExpression('/inspect the worker/i', LegacyMessage::text($old));
            }
        }
        $this->assertSame('The environment did not reach a running state. Inspect the worker before retrying.',
            LegacyMessage::text('Environment provisioning did not reach running; inspect the worker before applying managed synchronization.'));
    }

    public function test_uncertain_site_operations_warn_against_retry_until_confirmed(): void
    {
        foreach ([
            'deletion-could-not-be-confirmed-ask-management',
            'the-worker-operation-could-not-be-confirmed',
            'the-request-failed-or-its-outcome-is-unknown-do-not-retry-until-the-outcome-is-known',
            'the-request-failed-or-its-outcome-is-unknown-the-reservation-was-retained-do-not-retry-until-the-outcome-is-known',
        ] as $key) {
            $this->assertStringContainsString('do not retry until the outcome is confirmed',
                Copy::text('messages.users.site-creation.'.$key));
        }
        $this->assertStringContainsString('address or port',
            Copy::text('messages.users.site-creation.the-worker-returned-a-site-with-an'));
    }

    public function test_missing_runtime_copy_is_not_silently_substituted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Copy::text('messages.not-a-real-key');
    }
}
