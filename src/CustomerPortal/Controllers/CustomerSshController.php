<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;

class CustomerSshController extends Controller
{
    /**
     * Save only the authenticated customer's keys and reconcile the aggregate.
     *
     * @param  Request  $request  Customer's public keys.
     * @param  int  $organization  Organization identifier.
     * @param  int  $site  Site identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerSsh  $ssh  Key ownership and reconciliation.
     * @return RedirectResponse Confirmed update or visible pending failure.
     */
    public function update(Request $request, int $organization, int $site, CustomerAccess $access, CustomerSsh $ssh): RedirectResponse
    {
        $member = $access->membership($request, $organization);
        abort_unless(in_array($member->role, ['owner', 'site_admin'], true) && $member->organization->allow_customer_ssh, 403);
        $record = $access->sites($member)->findOrFail($site);
        $environment = $record->environments()->where('name', 'development')->firstOrFail();
        $keys = $ssh->keys($request, true);
        if ($keys !== []) {
            $operations = app(SiteEnvironmentOperations::class);
            $operations->assertSyncIdle($record);
            $operations->assertIdle($environment);
            abort_unless($environment->status === 'ready', 409);
        }
        $ssh->save($environment, $keys, $request->user('customer')->id);
        if (! $ssh->reconcile($environment->id, $keys !== [], $request->user('customer')->id)) {
            return back()->withErrors(['ssh' => 'SSH changes were saved but could not be confirmed on the worker. Access may still be active; retry is pending.']);
        }

        return back()->with('status', $keys === [] ? 'Your SSH keys were removed.' : 'Your SSH keys were applied.');
    }
}
