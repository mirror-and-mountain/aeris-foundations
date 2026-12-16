<?php

namespace MM\Aeris\CustomerPortal\Services;

use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Support\Copy;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CustomerBillingGate
{
    /**
     * Prevent a billing-stopped site from restarting before its issue is resolved.
     *
     * @param  string  $siteId  Site identifier.
     * @return void
     */
    public function assertCanStart(string $siteId): void
    {
        $request = PortalSiteRequest::where('site_id', $siteId)->first();
        if (! $request) {
            return;
        }
        $subscription = $request->subscription;
        $blocked = in_array($subscription?->billing_status, [
            'payment_issue', 'stop_pending', 'stopped', 'restart_pending', 'deletion_pending',
            'recovery_required', 'cancelled', 'deleted',
        ], true) || ($request->billing_stop_reason === 'payment_issue' && $request->billing_stopped_environments !== null)
            || ($subscription?->cancellation_effective_at !== null && $subscription->cancellation_effective_at->isPast());
        if ($blocked) {
            throw new HttpException(409, Copy::text('pages.customer-portals.billing-start-blocked'));
        }
    }
}
