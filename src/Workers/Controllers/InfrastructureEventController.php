<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureIdentity;
use MM\Aeris\Workers\Jobs\BuildProvisioningWorkerBundle;
use MM\Aeris\Workers\Services\InfrastructureEvents;
use MM\Aeris\Workers\Services\InfrastructureInstallationPolicy;
use MM\Aeris\Workers\Services\WorkerBundleArchive;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InfrastructureEventController extends Controller
{
    /**
     * Report implemented protocol features to an authenticated connector.
     *
     * @param  Request  $request  GitHub OIDC request.
     * @return JsonResponse
     */
    public function capabilities(Request $request): JsonResponse
    {
        $this->identity($request);
        $policies = Schema::hasColumn('infrastructure_runs', 'installation_policy')
            && Schema::hasColumn('infrastructure_runs', 'release_snapshot');
        $bundles = $policies && $this->hasBootstrapSchema();

        // The run-specific bundle registers its worker in the run's pool, so bundles imply enrollment.
        return response()->json(['contract_version' => 1, 'events' => true,
            'installation_policy' => $policies, 'bootstrap_bundle' => $bundles, 'enrollment' => $bundles])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Return only the authenticated run's validated, immutable policy snapshot.
     *
     * @param  Request  $request  GitHub OIDC request.
     * @param  InfrastructureInstallationPolicy  $policies  Recorded policy validator.
     * @return JsonResponse
     */
    public function installationPolicy(Request $request, InfrastructureInstallationPolicy $policies): JsonResponse
    {
        $identity = $this->identity($request);
        abort_unless(Schema::hasColumn('infrastructure_runs', 'installation_policy')
            && Schema::hasColumn('infrastructure_runs', 'release_snapshot'), 503, 'Provisioning migrations are required.');
        try {
            $snapshot = $policies->forRun($identity);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409)->header('Cache-Control', 'no-store');
        }
        if ($snapshot['releases'] === null) {
            return response()->json(['message' => 'The recorded release selection is unavailable.'], 409)->header('Cache-Control', 'no-store');
        }

        return response()->json(['contract_version' => 1, 'request_id' => $identity->id,
            'pool_id' => (int) $identity->worker_pool_id, 'profile' => $identity->profile,
            'pool_mode' => $snapshot['profile']->pool_mode, 'private_address' => $identity->private_address,
            'api_port' => $snapshot['profile']->worker->api_port, 'releases' => $snapshot['releases'],
            'installation_policy' => $snapshot['policy']])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Issue an encrypted-at-rest, short-lived credential for the run's private worker.
     *
     * @param  Request  $request  GitHub OIDC request.
     * @param  InfrastructureInstallationPolicy  $policies  Recorded policy validator.
     * @return JsonResponse
     */
    public function bootstrapToken(Request $request, InfrastructureInstallationPolicy $policies): JsonResponse
    {
        $identity = $this->identity($request);
        abort_unless($this->hasBootstrapSchema()
            && Schema::hasColumn('infrastructure_runs', 'installation_policy')
            && Schema::hasColumn('infrastructure_runs', 'release_snapshot'), 503, 'Provisioning migrations are required.');

        $queue = config('aeris.worker_bundle_queue_connection', 'database');
        if (in_array(config('queue.connections.'.$queue.'.driver'), [null, 'sync', 'null', 'deferred', 'background'], true)
            || (in_array(config('queue.connections.'.$queue.'.driver'), ['database', 'redis'], true)
                && (int) config('queue.connections.'.$queue.'.retry_after', 0) <= 900)) {
            return response()->json(['message' => 'A durable worker bundle queue is not configured.'], 503)
                ->header('Cache-Control', 'no-store');
        }

        try {
            $issued = DB::transaction(function () use ($identity, $policies): array {
                $run = DB::table('infrastructure_runs')->where('id', $identity->id)->lockForUpdate()->first();
                abort_unless($run, 404);
                if (! in_array($run->status, ['queued', 'in_progress', 'success'], true)) {
                    return ['error' => 'The provisioning run is not eligible for worker installation.', 'status' => 409];
                }
                try {
                    $snapshot = $policies->forRun($run);
                } catch (RuntimeException $exception) {
                    return ['error' => $exception->getMessage(), 'status' => 409];
                }
                if ($snapshot['releases'] === null) {
                    return ['error' => 'The recorded release selection is unavailable.'];
                }
                if ($run->bootstrap_token_used_at !== null || $run->bundle_state === 'consumed') {
                    return ['error' => 'The worker bundle credential has already been consumed.', 'status' => 410];
                }
                if ($run->bundle_state === 'failed') {
                    return ['error' => 'The worker bundle could not be built for this provisioning run.', 'status' => 409];
                }

                $expiresAt = now()->addMinutes(30);
                if ($run->bootstrap_token_hash !== null && $run->bootstrap_token_encrypted !== null
                    && $run->bootstrap_token_expires_at !== null
                    && now()->lt($run->bootstrap_token_expires_at)) {
                    $dispatch = in_array($run->bundle_state, ['pending', 'queued'], true);
                    if ($dispatch) {
                        DB::table('infrastructure_runs')->where('id', $identity->id)->update([
                            'bundle_state' => 'queued',
                            'updated_at' => now(),
                        ]);
                    }

                    return ['token' => Crypt::decryptString($run->bootstrap_token_encrypted),
                        'expires_at' => $run->bootstrap_token_expires_at, 'dispatch' => $dispatch];
                }
                $token = bin2hex(random_bytes(32));
                $dispatch = in_array($run->bundle_state, ['pending', 'queued'], true);
                DB::table('infrastructure_runs')->where('id', $identity->id)->update([
                    'bootstrap_token_hash' => hash('sha256', $token),
                    'bootstrap_token_encrypted' => Crypt::encryptString($token),
                    'bootstrap_token_expires_at' => $expiresAt,
                    'bundle_state' => $dispatch ? 'queued' : $run->bundle_state,
                    'updated_at' => now(),
                ]);

                return ['token' => $token, 'expires_at' => $expiresAt, 'dispatch' => $dispatch];
            });
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The worker bootstrap credential could not be issued.'], 500)
                ->header('Cache-Control', 'no-store');
        }
        if (isset($issued['error'])) {
            return response()->json(['message' => $issued['error']], $issued['status'] ?? 409)
                ->header('Cache-Control', 'no-store');
        }
        if ($issued['dispatch']) {
            try {
                BuildProvisioningWorkerBundle::dispatch($identity->id)->onConnection($queue)->onQueue('worker-bundles');
            } catch (\Throwable $exception) {
                report($exception);
                DB::table('infrastructure_runs')->where('id', $identity->id)->where('bundle_state', 'queued')
                    ->update(['bundle_state' => 'failed', 'bundle_error' => 'Worker bundle job could not be queued.', 'updated_at' => now()]);
                app(AlertEvents::class)->infrastructure($identity->id, AlertType::InfrastructureFailed);

                return response()->json(['message' => 'The worker bundle could not be queued.'], 503)
                    ->header('Cache-Control', 'no-store');
            }
        }

        return response()->json([
            'contract_version' => 1,
            'request_id' => $identity->id,
            'bootstrap_token' => $issued['token'],
            'expires_at' => $issued['expires_at'],
            'bundle_url' => url('/api/v1/infrastructure/provisioning/worker-bundle'),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Poll for the private bundle and consume it once from the run's exact private IP.
     *
     * @param  Request  $request  New worker's private-network request.
     * @param  WorkerBundleArchive  $archives  Encrypted private download storage.
     * @return JsonResponse|StreamedResponse
     */
    public function workerBundle(Request $request, WorkerBundleArchive $archives): JsonResponse|StreamedResponse
    {
        abort_unless($this->hasBootstrapSchema(), 503, 'Provisioning migrations are required.');
        $token = $request->bearerToken() ?? '';
        if (! preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            return response()->json(['message' => 'Invalid bootstrap credential.'], 401)->header('Cache-Control', 'no-store');
        }

        try {
            $result = DB::transaction(function () use ($request, $archives, $token): array {
                $run = DB::table('infrastructure_runs')->where('bootstrap_token_hash', hash('sha256', $token))
                    ->lockForUpdate()->first();
                if (! $run) {
                    return ['status' => 401, 'message' => 'Invalid bootstrap credential.'];
                }
                $expectedAddress = explode('/', (string) $run->private_address, 2)[0];
                if (! IpUtils::checkIp((string) $request->ip(), [$expectedAddress])) {
                    return ['status' => 404, 'message' => 'Provisioning run not found.'];
                }
                if ($run->bootstrap_token_used_at !== null || $run->bundle_state === 'consumed'
                    || $run->bootstrap_token_expires_at === null || now()->gte($run->bootstrap_token_expires_at)) {
                    return ['status' => 410, 'message' => 'Bootstrap credential expired or already used.'];
                }
                if (in_array($run->bundle_state, ['pending', 'queued', 'building'], true)) {
                    return ['status' => 202, 'state' => $run->bundle_state];
                }
                if ($run->bundle_state === 'failed') {
                    return ['status' => 409, 'message' => 'Worker bundle build failed.'];
                }
                if ($run->bundle_state !== 'ready' || $run->worker_connection_id === null) {
                    return ['status' => 409, 'message' => 'Worker bundle is unavailable.'];
                }

                $contents = $archives->read($run->id);
                $worker = DB::table('worker_connections')->where('id', $run->worker_connection_id)->first();
                if (! $worker) {
                    return ['status' => 409, 'message' => 'Worker bundle is unavailable.'];
                }
                DB::table('infrastructure_runs')->where('id', $run->id)->update([
                    'bootstrap_token_hash' => null,
                    'bootstrap_token_encrypted' => null,
                    'bootstrap_token_used_at' => now(),
                    'bundle_state' => 'consumed',
                    'updated_at' => now(),
                ]);

                return ['status' => 200, 'contents' => $contents,
                    'filename' => 'aeris-worker-'.$worker->source_version.'-linux-amd64.tar.gz', 'id' => $run->id];
            });
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The worker bundle could not be read.'], 503)
                ->header('Cache-Control', 'no-store');
        }
        if ($result['status'] !== 200) {
            $response = response()->json(array_filter([
                'message' => $result['message'] ?? null,
                'state' => $result['state'] ?? null,
            ], fn ($value) => $value !== null), $result['status'])->header('Cache-Control', 'no-store');
            if ($result['status'] === 202) {
                $response->header('Retry-After', '10');
            }

            return $response;
        }

        $archives->delete($result['id']);

        return response()->streamDownload(function () use ($result): void {
            echo $result['contents'];
        }, $result['filename'], [
            'Content-Type' => 'application/gzip',
            'Content-Length' => (string) strlen($result['contents']),
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Journal one event after authenticating the exact workflow run.
     *
     * @param  Request  $request  GitHub OIDC request.
     * @param  InfrastructureEvents  $events  Durable event journal.
     * @return JsonResponse
     */
    public function store(Request $request, InfrastructureEvents $events): JsonResponse
    {
        $identity = $this->identity($request);
        if (strlen($request->getContent()) > 8192 || ! $request->isJson()) {
            return response()->json(['message' => 'Invalid provisioning event.'], 422)->header('Cache-Control', 'no-store');
        }
        try {
            $id = $events->record($identity, $request->json()->all());
        } catch (RuntimeException $exception) {
            if (! in_array($exception->getCode(), [409, 422], true)) {
                report($exception);

                return response()->json(['message' => 'The provisioning event could not be recorded.'], 500)
                    ->header('Cache-Control', 'no-store');
            }

            return response()->json(['message' => $exception->getMessage()], $exception->getCode())->header('Cache-Control', 'no-store');
        }

        return response()->json(['accepted' => true, 'event_id' => $id])->header('Cache-Control', 'no-store');
    }

    /**
     * Reconcile a previously submitted event without replaying the mutation.
     *
     * @param  Request  $request  GitHub OIDC request.
     * @param  string  $event  Previously issued event UUID.
     * @return JsonResponse
     */
    public function show(Request $request, string $event): JsonResponse
    {
        $identity = $this->identity($request);
        $stored = DB::table('infrastructure_run_events')->where('infrastructure_run_id', $identity->id)
            ->where('id', $event)->first();
        abort_unless($stored, 404);

        return response()->json(['accepted' => true, 'event' => json_decode($stored->payload, true, flags: JSON_THROW_ON_ERROR)])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Require an available journal and a verified request-scoped GitHub identity.
     *
     * @param  Request  $request  Incoming connector request.
     * @return stdClass Confirmed run.
     */
    private function identity(Request $request): stdClass
    {
        abort_unless(Schema::hasTable('infrastructure_run_events')
            && Schema::hasColumn('infrastructure_runs', 'operation')
            && Schema::hasColumn('infrastructure_runs', 'commit_sha'), 503, 'Provisioning migrations are required.');
        try {
            return app(InfrastructureIdentity::class)->authenticate($request->bearerToken() ?? '');
        } catch (RuntimeException $exception) {
            abort($exception->getCode() === 503 ? 503 : 401, $exception->getMessage());
        }
    }

    /**
     * Require every column used by the run-scoped bootstrap protocol.
     *
     * @return bool Whether the bootstrap migration is installed.
     */
    private function hasBootstrapSchema(): bool
    {
        foreach ([
            'bootstrap_token_hash', 'bootstrap_token_encrypted', 'bootstrap_token_expires_at',
            'bootstrap_token_used_at', 'bundle_state', 'bundle_error', 'worker_connection_id',
        ] as $column) {
            if (! Schema::hasColumn('infrastructure_runs', $column)) {
                return false;
            }
        }

        return true;
    }
}
