<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\CloudflareTunnel;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Support\Copy;

class CloudflareTunnelManager
{
    /**
     * Create the service with its dependencies.
     *
     * @param  CloudflareApi  $api
     * @return void
     */
    public function __construct(private CloudflareApi $api) {}

    /**
     * Reserve and create a remotely managed Cloudflare tunnel for a worker.
     *
     * @param  int  $workerId
     * @return void
     */
    public function create(int $workerId): void
    {
        $account = $this->api->identifier($this->api->setting('account_id'), '/\A[a-f0-9]{32}\z/i');
        $this->api->token(true);
        $record = DB::connection()->transaction(function () use ($workerId, $account): CloudflareTunnel {
            $worker = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
            if ($worker->cloudflareTunnel()->exists()) {
                throw ValidationException::withMessages(['worker' => Copy::text('messages.cloudflare-tunnel-manager.this-worker-already-has-a-tunnel-or-3621424')]);
            }
            $key = (string) Str::uuid();

            return $worker->cloudflareTunnel()->create([
                'account_id' => $account, 'request_key' => $key, 'name' => 'aeris-'.$key, 'state' => 'creating',
            ]);
        });
        $result = $this->api->request('POST', "/accounts/$account/cfd_tunnel", [
            'name' => $record->name, 'config_src' => 'cloudflare',
        ], true);
        $id = $this->api->identifier($result['id'] ?? null, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        if (($result['name'] ?? null) !== $record->name
            || (isset($result['account_tag']) && $result['account_tag'] !== $account)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-tunnel-manager.cloudflare-returned-an-unexpected-tunnel-inspect-cloudflare-169edf9'));
        }
        DB::connection()->transaction(function () use ($workerId, $record, $id): void {
            $worker = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
            $current = $worker->cloudflareTunnel()->lockForUpdate()->first();
            if (! $current || $current->id !== $record->id || $current->request_key !== $record->request_key || $current->state !== 'creating') {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-tunnel-manager.the-original-tunnel-reservation-no-longer-exists-eb63924'));
            }
            $current->remote_id = $id;
            $current->state = 'recorded';
            $current->saveOrFail();
        });
    }

    /**
     * Delete a known tunnel while retaining uncertain outcomes.
     *
     * @param  int  $workerId
     * @param  string  $confirmation
     * @return void
     */
    public function delete(int $workerId, string $confirmation): void
    {
        $this->api->token(true);
        $record = DB::connection()->transaction(function () use ($workerId, $confirmation): CloudflareTunnel {
            $worker = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
            $record = $worker->cloudflareTunnel()->lockForUpdate()->firstOrFail();
            if ($record->name !== $confirmation) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.cloudflare-tunnel-manager.enter-the-tunnel-name-to-confirm-deletion-6b37501')]);
            }
            if ($record->state !== 'recorded' || $record->remote_id === null) {
                throw ValidationException::withMessages(['worker' => Copy::text('messages.cloudflare-tunnel-manager.this-tunnel-has-an-unresolved-operation-inspect-a705caf')]);
            }
            $record->state = 'deleting';
            $record->saveOrFail();

            return $record;
        });
        $account = $this->api->identifier($record->account_id, '/\A[a-f0-9]{32}\z/i');
        $id = $this->api->identifier($record->remote_id, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        $result = $this->api->request('DELETE', "/accounts/$account/cfd_tunnel/$id", write: true);
        if (($result['id'] ?? null) !== $id) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-tunnel-manager.cloudflare-returned-an-unexpected-tunnel-deletion-response-0ea461a'));
        }
        DB::connection()->transaction(function () use ($workerId, $record): void {
            $worker = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
            $current = $worker->cloudflareTunnel()->lockForUpdate()->first();
            if (! $current || $current->id !== $record->id || $current->state !== 'deleting') {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-tunnel-manager.the-original-tunnel-reservation-no-longer-exists-eb63924'));
            }
            $current->deleteOrFail();
        });
    }

    /**
     * Release a tunnel reservation without modifying Cloudflare.
     *
     * @param  int  $workerId
     * @param  string  $confirmation
     * @return void
     */
    public function release(int $workerId, string $confirmation): void
    {
        DB::connection()->transaction(function () use ($workerId, $confirmation): void {
            $worker = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
            $record = $worker->cloudflareTunnel()->lockForUpdate()->firstOrFail();
            if ($record->name !== $confirmation) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.cloudflare-tunnel-manager.enter-the-tunnel-name-to-release-the-dcde8c6')]);
            }
            $record->deleteOrFail();
        });
    }
}
