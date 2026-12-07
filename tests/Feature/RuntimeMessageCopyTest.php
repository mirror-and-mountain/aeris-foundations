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
            $this->assertDoesNotMatchRegularExpression('/contact management|ask management|inspect the worker/i', LegacyMessage::text($old));
        }
    }

    public function test_missing_runtime_copy_is_not_silently_substituted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Copy::text('messages.not-a-real-key');
    }
}
