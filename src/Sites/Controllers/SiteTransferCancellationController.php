<?php

namespace MM\Aeris\Sites\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\IssueActions;
use MM\Aeris\Support\Copy;

class SiteTransferCancellationController extends Controller
{
    /**
     * Ask a running backup transfer, and the recovery that owns it, to stop.
     *
     * @param  Request  $request  Confirmed operator request.
     * @return RedirectResponse Back to the site with the outcome.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $actions = IssueActions::forRequest($request);
        abort_unless($actions->permitted('backup.cancel-transfer'), 403);
        $site = Site::findOrFail($request->route('site'));
        abort_unless($site->organization_id === (string) $request->route('organization'), 404);
        $request->validate(['confirmation' => ['required', 'string', Rule::in([$site->slug])]]);
        $backup = SiteBackup::where('site_id', $site->id)->findOrFail($request->route('backup'));
        DB::transaction(function () use ($actions, $backup, $site): void {
            $site = Site::whereKey($site->id)->lockForUpdate()->firstOrFail();
            $recovery = $backup->site_recovery_id === null ? null
                : SiteRecovery::whereKey($backup->site_recovery_id)->where('site_id', $site->id)->lockForUpdate()->firstOrFail();
            $current = SiteBackup::whereKey($backup->id)->where('site_id', $site->id)->lockForUpdate()->firstOrFail();
            $actions->authorize('backup.cancel-transfer', $site, $current);
            if ($recovery && in_array($recovery->state, ['queued', 'running', 'unknown'], true)) {
                $recovery->update(['state' => 'unknown', 'operation_generation' => $recovery->operation_generation + 1,
                    'error' => Copy::text('pages.sites.show.operation-review.cancellation-requested')]);
            }
            $current->update(['state' => 'unknown', 'phase' => 'cancellation_requested',
                'transfer_cancel_requested_at' => now(), 'error' => Copy::text('pages.sites.show.operation-review.cancellation-requested')]);
        });

        return back()->with('status_type', 'warning')->with('status', Copy::text('pages.sites.show.operation-review.cancellation-requested'));
    }
}
