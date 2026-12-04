<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Support\Copy;
use RuntimeException;

class LocalSiteRegistry
{
    /**
     * Synchronize a local worker site and its original environment.
     *
     * @param  array{slug: string, title: string, port: int, url: string, status: string, error: ?string}  $data
     * @param  int|null  $workerId
     * @param  int|null  $reservationId
     * @return void
     */
    public function sync(array $data, ?int $workerId = null, ?int $reservationId = null): void
    {
        $retained = SiteRecovery::where('kind', 'migration')->where('state', 'ready')->where('destination_worker_id', '!=', $workerId)->get()
            ->contains(fn ($recovery) => collect($recovery->environments)->contains(fn ($entry) => $entry['worker_id'] === $workerId && $entry['slug'] === $data['slug']));
        if ($retained) {
            if ($data['status'] !== 'stopped') {
                throw new RuntimeException(Copy::text('messages.local-site-registry.a-retained-migration-source-is-no-longer-5e27721'));
            }

            return;
        }
        DB::transaction(function () use ($data, $workerId, $reservationId): void {
            if (isset($data['source_site_slug'])) {
                $environment = SiteEnvironment::where('worker_site_slug', $data['slug'])
                    ->where('worker_connection_id', $workerId)
                    ->whereHas('site', fn ($query) => $query->whereNull('organization_id'))->lockForUpdate()->first();
                if ($environment === null || ! $environment->worker_claim_confirmed
                    || $environment->site->slug !== ($data['theme_slug'] ?? null)
                    || $environment->name !== ($data['environment'] ?? null)
                    || $environment->site->rootEnvironment?->worker_site_slug !== $data['source_site_slug']
                    || $environment->port !== $data['port']) {
                    throw new RuntimeException(Copy::text('messages.local-site-registry.a-managed-child-is-unconfirmed-or-not-1161cb7'));
                }
                if (! $environment->worker_action_pending && ! $environment->worker_deletion_pending) {
                    $environment->update(['title' => $data['title'], 'status' => $data['status'], 'error' => $data['error']]);
                }

                return;
            }
            $site = Site::query()->where('slug', $data['slug'])->lockForUpdate()->first() ?? new Site(['slug' => $data['slug']]);
            if ($site->exists && $site->organization_id !== null) {
                throw new RuntimeException(Copy::text('messages.local-site-registry.a-worker-site-conflicts-with-an-organization-963699f'));
            }
            $environment = $site->exists ? $site->rootEnvironment : null;
            if (($environment && $environment->worker_connection_id !== $workerId) || ($workerId !== null && ! $environment)) {
                throw new RuntimeException(Copy::text('messages.local-site-registry.a-worker-site-conflicts-with-a-site-3f2c8a0'));
            }
            if ($reservationId !== null && (! $environment || $site->id !== $reservationId || $environment->worker_claim_confirmed)) {
                throw new RuntimeException(Copy::text('messages.local-site-registry.the-original-worker-reservation-no-longer-exists-9a04ce7'));
            }
            if ($environment && ! $environment->worker_claim_confirmed && $reservationId === null) {
                throw new RuntimeException(Copy::text('messages.local-site-registry.the-worker-site-reservation-is-not-confirmed-0c4c7b6'));
            }
            if ($environment && ($environment->worker_action_pending || $environment->worker_deletion_pending)) {
                return;
            }
            $site->title = $data['title'];
            $site->save();
            $site->environments()->updateOrCreate(
                ['name' => $data['environment'] ?? 'development'],
                [
                    'worker_site_slug' => $data['slug'],
                    'title' => $data['title'],
                    'port' => $data['port'],
                    'url' => $data['url'],
                    'status' => $data['status'],
                    'error' => $data['error'],
                    'worker_connection_id' => $workerId,
                    'worker_claim_confirmed' => true,
                    'pending_url' => null,
                ],
            );
            if (str_starts_with($data['url'], 'https://')) {
                try {
                    app(SiteEnvironmentOperations::class)->reserveAddress($site->rootEnvironment()->firstOrFail(), $data['url']);
                } catch (ValidationException $exception) {
                    throw new RuntimeException(Copy::text('messages.local-site-registry.the-worker-address-conflicts-with-another-environment-d1d890c'), previous: $exception);
                }
            }
        });
    }

    /**
     * Mark absent local worker sites without deleting their portal records.
     *
     * @param  array<int, string>  $slugs
     * @param  int|null  $workerId
     * @return void
     */
    public function markMissing(array $slugs, ?int $workerId = null): void
    {
        SiteEnvironment::query()->whereHas('site', fn ($query) => $query->whereColumn('sites.slug', 'site_environments.worker_site_slug'))
            ->whereNotNull('worker_site_slug')
            ->where('worker_connection_id', $workerId)
            ->where('worker_claim_confirmed', true)
            ->whereNull('worker_action_pending')->where('worker_deletion_pending', false)
            ->whereHas('site', fn ($query) => $query->whereNull('organization_id'))
            ->whereNotIn('worker_site_slug', $slugs)
            ->update([
                'status' => 'missing',
                'error' => Copy::text('messages.local-site-registry.the-worker-no-longer-reports-this-site-4fc1339'),
            ]);
    }
}
