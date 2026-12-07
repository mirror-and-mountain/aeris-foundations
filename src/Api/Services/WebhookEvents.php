<?php

namespace MM\Aeris\Api\Services;

use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Api\Models\WebhookDelivery;
use MM\Aeris\Api\Models\WebhookEndpoint;
use MM\Aeris\Api\Models\WebhookEvent;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\Sites\Models\SiteEnvironment;
use RuntimeException;

class WebhookEvents
{
    /**
     * Translate confirmed model transitions into durable, scoped environment events.
     *
     * @param  SiteEnvironment  $environment  The environment being saved transactionally.
     * @param  bool  $created  Whether this is the initial insert rather than a later update.
     * @return void
     */
    public function changed(SiteEnvironment $environment, bool $created = false): void
    {
        $status = $environment->status;
        $previous = $environment->getOriginal('status');
        $action = $environment->getOriginal('worker_action_pending');
        $type = null;
        if ($action && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending) {
            $type = match ($action) {
                'start' => $status === 'ready' ? 'environment.started' : 'environment.operation_resolved',
                'stop' => $status === 'stopped' ? 'environment.stopped' : 'environment.operation_resolved',
                'remove' => $status === 'removed' ? 'environment.removed' : 'environment.operation_resolved',
                'address' => 'environment.address_changed', default => null,
            };
        }
        if ($type === null && ($status !== $previous || $created
            || $environment->wasChanged('worker_claim_confirmed'))) {
            $provisioning = $created || $previous === 'provisioning' || ! $environment->getOriginal('worker_claim_confirmed');
            $type = match (true) {
                $status === 'ready' && $environment->worker_claim_confirmed => $provisioning ? 'environment.provisioned' : 'environment.started',
                $status === 'stopped' && $environment->worker_claim_confirmed => 'environment.stopped',
                $status === 'removed' && $environment->worker_claim_confirmed => 'environment.removed',
                $status === 'failed' && ! $environment->worker_claim_confirmed => 'environment.provisioning_unconfirmed',
                $status === 'failed' => $provisioning ? 'environment.provisioning_failed' : 'environment.failed',
                default => null,
            };
        }
        if ($type === null && $environment->wasChanged('url') && $environment->worker_claim_confirmed
            && ! $environment->worker_action_pending && $environment->getOriginal('url') !== null) {
            $type = 'environment.address_changed';
        }
        if ($type !== null && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending) {
            $this->record($environment, $type, $action);
        }
    }

    /**
     * Store payloads and fan-out records in the same transaction as the state change.
     *
     * @param  SiteEnvironment  $environment  The authorized source record.
     * @param  string  $type  The supported event name.
     * @param  string|null  $action  The lifecycle action when applicable.
     * @return void
     */
    public function record(SiteEnvironment $environment, string $type, ?string $action = null): void
    {
        DB::transaction(function () use ($environment, $type, $action): void {
            $site = $environment->site()->firstOrFail();
            $endpoints = WebhookEndpoint::where('enabled', true)->whereJsonContains('events', $type)
                ->where(fn ($query) => $query->whereNull('organization_id')->orWhere('organization_id', $site->organization_id))->get();
            if ($endpoints->isEmpty()) {
                return;
            }
            $id = (string) Str::uuid();
            $environmentData = ApiResources::environment($environment);
            if ($type === 'environment.deleted') {
                $environmentData['runtime_ready'] = false;
                $environmentData['display_status'] = 'deleted';
                $environmentData['links'] = ['site' => null, 'wordpress_admin' => null];
            }
            $event = WebhookEvent::create([
                'id' => $id, 'organization_id' => $site->organization_id, 'type' => $type, 'created_at' => now(),
                'payload' => ['id' => $id, 'type' => $type, 'api_version' => '1', 'occurred_at' => now()->toIso8601String(),
                    'organization_id' => $site->organization_id, 'data' => [
                        'site' => $site->only(['id', 'organization_id', 'slug', 'title']),
                        'environment' => $environmentData, 'action' => $action,
                        'needs_reconciliation' => str_ends_with($type, '_unconfirmed'),
                    ]],
            ]);
            foreach ($endpoints as $endpoint) {
                WebhookDelivery::create(['id' => (string) Str::uuid(), 'webhook_endpoint_id' => $endpoint->id,
                    'webhook_event_id' => $event->id, 'state' => 'pending', 'next_attempt_at' => now()]);
            }
            DB::afterCommit(function (): void {
                try {
                    app(WebhookDeliveries::class)->dispatchDue();
                } catch (Exception $exception) {
                    report(new RuntimeException('Webhook events were saved but could not be queued ('.class_basename($exception).'). The webhook scheduler will retry dispatch.'));
                }
            });
        });
    }
}
