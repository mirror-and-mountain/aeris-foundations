<?php

namespace MM\Aeris\Portal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;

class QueueWorkerController extends Controller
{
    /**
     * Ask every queue worker to exit after its current job so its supervisor restarts it with fresh code.
     *
     * @param  Request  $request  SuperAdmin request.
     * @return RedirectResponse Restart outcome.
     */
    public function restart(Request $request): RedirectResponse
    {
        abort_unless($request->user('web')?->role === PortalRole::SuperAdmin, 403);
        if (! in_array(config('queue.connections.'.config('queue.default').'.driver'), ['database', 'redis'], true)) {
            return back()->withErrors(['queue' => Copy::text('pages.shared.issues.queue.unavailable')]);
        }
        Artisan::call('queue:restart');

        return back()->with('status_type', 'success')->with('status', Copy::text('pages.shared.issues.queue.restart-requested'));
    }
}
