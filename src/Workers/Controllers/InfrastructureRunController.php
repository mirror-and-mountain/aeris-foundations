<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureActions;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\WorkerPools;
use Symfony\Component\HttpFoundation\IpUtils;

class InfrastructureRunController extends Controller
{
    /**
     * Show the configured target and recent preparation runs for one pool.
     *
     * @param  WorkerPool  $pool  Selected policy.
     * @return View
     */
    public function index(WorkerPool $pool): View
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);

        return view('aeris::workers.pools.runs', [
            'pool' => $pool,
            'profile' => match ($pool->mode) {
                'shared' => 'krystal-ubuntu-shared',
                'dedicated-site' => 'krystal-ubuntu-dedicated',
                'dedicated-organization' => 'krystal-ubuntu-organization',
            },
            'runs' => DB::table('infrastructure_runs')->where('worker_pool_id', $pool->id)->latest()->limit(25)->get(),
        ]);
    }

    /**
     * Journal each attempt before dispatch so an ambiguous result remains visible.
     *
     * @param  Request  $request  Operator preparation inputs.
     * @param  WorkerPool  $pool  Selected policy.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @return RedirectResponse
     */
    public function store(Request $request, WorkerPool $pool, InfrastructureActions $github): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled() && $pool->enabled, 404);
        $data = $request->validate([
            'profile' => ['required', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D'],
            'preflight' => ['required', 'boolean'],
            'private_address' => ['required', 'string', 'max:18', function ($attribute, $value, $fail): void {
                [$ip, $prefix] = array_pad(explode('/', $value, 2), 2, '');
                if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    || ! preg_match('/^([89]|[12][0-9]|30)$/D', $prefix)
                    || ! IpUtils::checkIp($ip, ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'])) {
                    $fail(Copy::text('messages.infrastructure-runs.address'));

                    return;
                }
                $mask = (1 << (32 - (int) $prefix)) - 1;
                $host = ip2long($ip) & $mask;
                if ($host === 0 || $host === $mask || (int) $prefix < (str_starts_with($ip, '10.') ? 8 : (str_starts_with($ip, '172.') ? 12 : 16))) {
                    $fail(Copy::text('messages.infrastructure-runs.address'));
                }
            }],
        ]);
        $target = $github->target();
        $id = (string) Str::uuid();
        DB::table('infrastructure_runs')->insert($target + $data + [
            'id' => $id, 'worker_pool_id' => $pool->id, 'status' => 'unconfirmed',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $run = $github->dispatch([
            'environment' => $target['environment'], 'pool_id' => (string) $pool->id,
            'request_id' => $id, 'profile' => $data['profile'], 'pool_mode' => $pool->mode,
            'private_address' => $data['private_address'], 'preflight' => $data['preflight'] ? 'true' : 'false',
        ]);
        DB::table('infrastructure_runs')->where('id', $id)->update(['run_id' => $run, 'status' => 'queued', 'updated_at' => now()]);

        return to_route('infrastructure.runs.index', $pool)->with('status', Copy::text('messages.infrastructure-runs.sent'));
    }

    /**
     * Refresh GitHub status without changing pool membership or readiness.
     *
     * @param  WorkerPool  $pool  Owning pool.
     * @param  string  $run  Local request UUID.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @return RedirectResponse
     */
    public function refresh(WorkerPool $pool, string $run, InfrastructureActions $github): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $record = DB::table('infrastructure_runs')->where('worker_pool_id', $pool->id)->where('id', $run)->first();
        abort_unless($record && $record->run_id && $record->repository === $github->target()['repository'], 404);
        DB::table('infrastructure_runs')->where('id', $run)->update([
            'status' => $github->status($record->run_id), 'updated_at' => now(),
        ]);

        return to_route('infrastructure.runs.index', $pool);
    }
}
