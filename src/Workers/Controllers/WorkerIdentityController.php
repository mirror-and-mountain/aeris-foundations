<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use MM\Aeris\Workers\Services\WorkerBundle;
use MM\Aeris\Workers\Services\WorkerCertificates;
use MM\Aeris\Workers\Services\WorkerPrivateFiles;
use MM\Aeris\Workers\Services\WorkerUsage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkerIdentityController extends Controller
{
    /**
     * Prepare new credentials without changing the currently trusted identity.
     *
     * @param  Request  $request  Password-confirmed operator request.
     * @param  WorkerConnection  $worker  Bundled worker to renew.
     * @param  WorkerUsage  $usage  Pending-operation checks.
     * @return RedirectResponse
     */
    public function store(Request $request, WorkerConnection $worker, WorkerUsage $usage): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'in:'.$worker->name]]);
        DB::transaction(function () use ($worker, $usage): void {
            $worker = WorkerConnection::whereKey($worker->id)->lockForUpdate()->firstOrFail();
            abort_unless($worker->tls_identity !== null && WorkerBundle::validEndpoint($worker->url), 422, Copy::text('pages.workers.show.identity.bundled-only'));
            abort_if($usage->hasPendingWork($worker) || SiteEnvironment::where('worker_connection_id', $worker->id)
                ->where(fn ($query) => $query->whereNotNull('worker_action_pending')->orWhere('worker_deletion_pending', true)
                    ->orWhereIn('status', ['provisioning', 'operating', 'purging']))->exists(), 409, Copy::text('pages.workers.show.identity.busy'));
            $files = new WorkerPrivateFiles;
            try {
                $identity = (new WorkerCertificates)->generate(parse_url($worker->url, PHP_URL_HOST), $files);
            } finally {
                $files->clean();
            }
            $id = (string) Str::uuid();
            $expires = now()->addDay()->toIso8601String();
            $bundle = $this->bundle($worker, $identity, $id, $expires);
            $worker->forceFill(['pending_tls_renewal' => [
                'id' => $id, 'bundle' => $bundle, 'sha256' => hash('sha256', $bundle),
                'downloaded_at' => null, 'download_expires_at' => $expires,
                'host_credentials' => array_intersect_key($identity, array_flip(['server_cert', 'server_key'])),
                'tls_expires_at' => date(DATE_ATOM, openssl_x509_parse($identity['server_cert'])['validTo_time_t']),
                'identity' => array_intersect_key($identity, array_flip(['ca_cert', 'client_cert', 'client_key'])),
            ]])->saveOrFail();
        });

        return back()->with('status', Copy::text('pages.workers.show.identity.prepared'));
    }

    /**
     * Consume one private download without exposing the portal client key.
     *
     * @param  Request  $request  Request bound to the displayed renewal.
     * @param  WorkerConnection  $worker  Worker with a prepared renewal.
     * @return StreamedResponse
     */
    public function download(Request $request, WorkerConnection $worker): StreamedResponse
    {
        $data = $request->validate(['renewal_id' => ['required', 'uuid']]);
        $bundle = DB::transaction(function () use ($worker, $data): string {
            $worker = WorkerConnection::whereKey($worker->id)->lockForUpdate()->firstOrFail();
            $pending = $worker->pending_tls_renewal;
            abort_unless($pending !== null && $pending['id'] === $data['renewal_id'], 409);
            abort_unless($pending['bundle'] !== null && now()->lt($pending['download_expires_at']), 410);
            $bundle = $pending['bundle'];
            $pending['bundle'] = null;
            $pending['downloaded_at'] = now()->toIso8601String();
            $worker->forceFill(['pending_tls_renewal' => $pending])->saveOrFail();

            return $bundle;
        });

        return response()->streamDownload(fn () => print ($bundle), 'aeris-worker-identity-'.$worker->id.'.json', [
            'Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache', 'Expires' => '0', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Replace a lost or expired download without invalidating either identity.
     *
     * @param  Request  $request  Request bound to the displayed renewal.
     * @param  WorkerConnection  $worker  Worker with retained encrypted credentials.
     * @return RedirectResponse
     */
    public function reissue(Request $request, WorkerConnection $worker): RedirectResponse
    {
        $data = $request->validate(['renewal_id' => ['required', 'uuid']]);
        DB::transaction(function () use ($data, $worker): void {
            $worker = WorkerConnection::whereKey($worker->id)->lockForUpdate()->firstOrFail();
            $pending = $worker->pending_tls_renewal;
            abort_unless($pending !== null && $pending['id'] === $data['renewal_id'], 409);
            $pending['download_expires_at'] = now()->addDay()->toIso8601String();
            $pending['bundle'] = $this->bundle($worker, $pending['host_credentials'] + $pending['identity'],
                $pending['id'], $pending['download_expires_at']);
            $pending['sha256'] = hash('sha256', $pending['bundle']);
            $worker->forceFill(['pending_tls_renewal' => $pending])->saveOrFail();
        });

        return back()->with('status', Copy::text('pages.workers.show.identity.reissued'));
    }

    /**
     * Verify the new live mTLS identity before changing the saved connection.
     *
     * @param  Request  $request  Request bound to the displayed renewal identifier.
     * @param  WorkerConnection  $worker  Worker whose host was renewed.
     * @return RedirectResponse
     */
    public function activate(Request $request, WorkerConnection $worker): RedirectResponse
    {
        return $this->finish($request, $worker, true);
    }

    /**
     * Serialize only host-owned credentials and bind them to the current CA.
     *
     * @param  WorkerConnection  $worker  Unchanged active worker connection.
     * @param  array<string, string>  $identity  Newly issued credential material.
     * @param  string  $id  Prepared renewal identifier.
     * @param  string  $expires  Local application deadline.
     * @return string Private JSON download bytes.
     */
    private function bundle(WorkerConnection $worker, #[\SensitiveParameter] array $identity, string $id, string $expires): string
    {
        return json_encode([
            'kind' => 'aeris-worker-identity-renewal', 'version' => 1, 'id' => $id,
            'worker_url' => $worker->url, 'previous_ca_sha256' => hash('sha256', $worker->tls_identity['ca_cert']),
            'expires_at' => $expires, 'server_cert' => $identity['server_cert'],
            'server_key' => $identity['server_key'], 'ca_cert' => $identity['ca_cert'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Cancel an unused bundle or verify that the original identity is still live.
     *
     * @param  Request  $request  Request bound to the displayed renewal identifier.
     * @param  WorkerConnection  $worker  Worker whose renewal is being cancelled.
     * @return RedirectResponse
     */
    public function destroy(Request $request, WorkerConnection $worker): RedirectResponse
    {
        return $this->finish($request, $worker, false);
    }

    /**
     * Retain both identities if verification fails or a stale form is submitted.
     *
     * @param  Request  $request  Password-confirmed operator request.
     * @param  WorkerConnection  $worker  Connection to verify under its row lock.
     * @param  bool  $activate  Whether to promote the pending identity.
     * @return RedirectResponse
     */
    private function finish(Request $request, WorkerConnection $worker, bool $activate): RedirectResponse
    {
        $data = $request->validate(['renewal_id' => ['required', 'uuid']]);
        $verified = DB::transaction(function () use ($worker, $data, $activate): bool {
            $worker = WorkerConnection::whereKey($worker->id)->lockForUpdate()->firstOrFail();
            $pending = $worker->pending_tls_renewal;
            abort_unless($pending !== null && $pending['id'] === $data['renewal_id'], 409);
            if ($activate) {
                abort_unless($pending['downloaded_at'] !== null, 409);
            }
            if ($activate || $pending['downloaded_at'] !== null) {
                try {
                    (new AerisWorker($worker->url, $worker->token, $activate ? $pending['identity'] : $worker->tls_identity))->check();
                } catch (RuntimeException $exception) {
                    report($exception);

                    return false;
                }
            }
            if ($activate) {
                $worker->forceFill(['tls_identity' => $pending['identity'], 'tls_expires_at' => $pending['tls_expires_at'],
                    'connection_status' => 'online', 'checked_at' => now(), 'last_seen_at' => now(), 'connection_error' => null]);
            }
            $worker->forceFill(['pending_tls_renewal' => null])->saveOrFail();

            return true;
        });
        if (! $verified) {
            return back()->withErrors(['identity' => Copy::text('pages.workers.show.identity.verification-failed')]);
        }

        return back()->with('status', Copy::text($activate ? 'pages.workers.show.identity.activated' : 'pages.workers.show.identity.cancelled'));
    }
}
