<?php

namespace MM\Aeris\Sites\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Support\Copy;

class SiteTransferCancellationController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless($request->user('web')?->role === PortalRole::SuperAdmin, 403);
        $site = Site::findOrFail($request->route('site'));
        if ($request->route('organization') !== null) {
            abort_unless($site->organization_id === (int) $request->route('organization'), 404);
        } else {
            abort_unless($site->organization_id === null, 404);
        }
        $request->validate(['confirmation' => ['required', 'string', Rule::in([$site->slug])]]);
        if (! Schema::hasColumn('site_backups', 'transfer_cancel_requested_at')
            || ! Schema::hasColumn('site_recoveries', 'operation_generation')) {
            return back()->withErrors(['cancellation' => 'Cancellation is unavailable until the portal database update has completed. No cancellation was requested.']);
        }
        $backup = SiteBackup::where('site_id', $site->id)->findOrFail($request->route('backup'));
        DB::transaction(function () use ($backup, $site): void {
            $recovery = $backup->site_recovery_id === null ? null
                : SiteRecovery::whereKey($backup->site_recovery_id)->where('site_id', $site->id)->lockForUpdate()->firstOrFail();
            $current = SiteBackup::whereKey($backup->id)->where('site_id', $site->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($current->state, ['queued', 'running', 'transferring', 'unknown'], true), 409);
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
