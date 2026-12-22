<?php

namespace MM\Aeris\Sites\Services;

use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\ServicePlanChange;
use MM\Aeris\Sites\Models\Site;

class PlannedReservations
{
    /**
     * Purchase states whose worker capacity hold still covers every included environment.
     */
    private const HELD_STATES = ['provisioning', 'waiting_root'];

    /**
     * List included plan environments that plan sites on a worker have not created yet.
     *
     * A purchased plan keeps space for every included environment until the customer
     * creates it. Sites whose purchase hold is still on the worker are skipped because
     * the worker already counts that hold. A site changing plan in place keeps its new terms'
     * uncreated environments, and a site moving for a plan change keeps them on the destination.
     *
     * @param  int  $workerId  Worker whose capacity is being assessed.
     * @param  string|null  $exceptSiteId  Site whose own reservations are being consumed or replaced.
     * @return array<int, array{site_id: string, name: string, allocation: array<string, mixed>, size_id: string|null}>
     */
    public function forWorker(int $workerId, ?string $exceptSiteId = null): array
    {
        $reservations = [];
        $requests = PortalSiteRequest::whereNotNull('site_id')
            ->when($exceptSiteId !== null, fn ($query) => $query->where('site_id', '!=', $exceptSiteId))
            ->whereHas('site.rootEnvironment', fn ($query) => $query->where('worker_connection_id', $workerId))
            ->whereDoesntHave('purchase', fn ($query) => $query->where('hold_release_pending', true)
                ->orWhereIn('state', self::HELD_STATES))
            ->with('site.environments')->get();
        $resizing = ServicePlanChange::whereIn('state', ['queued', 'resizing'])->where('method', 'resize')
            ->whereIn('site_id', $requests->pluck('site_id'))->pluck('terms', 'site_id');
        foreach ($requests as $request) {
            array_push($reservations, ...$this->uncreated($request->site, $resizing[$request->site_id] ?? $request->plan_snapshot));
        }
        $moves = ServicePlanChange::where('state', 'moving')->where('destination_worker_id', $workerId)
            ->when($exceptSiteId !== null, fn ($query) => $query->where('site_id', '!=', $exceptSiteId))->get();
        foreach ($moves as $move) {
            $site = Site::with('environments')->find($move->site_id);
            if ($site !== null) {
                array_push($reservations, ...$this->uncreated($site, $move->terms));
            }
        }

        return $reservations;
    }

    /**
     * List a site's included environments under the given terms that it has not created.
     *
     * @param  Site  $site  Plan site.
     * @param  array<string, mixed>|null  $terms  Plan terms with environment sizes.
     * @return array<int, array{site_id: string, name: string, allocation: array<string, mixed>, size_id: string|null}>
     */
    public function uncreated(Site $site, ?array $terms): array
    {
        $existing = $site->environments->pluck('name')->all();
        $reservations = [];
        foreach ($terms['environments'] ?? [] as $name => $size) {
            if (in_array($name, $existing, true) || ! is_array($size['allocation'] ?? null)
                || ! ResourceAllocations::valid($size['allocation'], $name)) {
                continue;
            }
            $reservations[] = ['site_id' => $site->id, 'name' => $name, 'allocation' => $size['allocation'],
                'size_id' => is_string($size['id'] ?? null) ? $size['id'] : null];
        }

        return $reservations;
    }
}
