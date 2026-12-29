<?php

namespace MM\Aeris\Integrations\Cloudflare\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Support\Copy;
use RuntimeException;

class CloudflareRoutingController extends Controller
{
    /**
     * Create an isolated remotely managed tunnel for the selected worker.
     *
     * @param  Request  $request  The operator request.
     * @param  CloudflareRouting  $routing  The owned-resource manager.
     * @return RedirectResponse The result notice.
     */
    public function store(Request $request, CloudflareRouting $routing): RedirectResponse
    {
        $data = $request->validate(['worker_connection_id' => ['required', 'integer', 'min:1', 'exists:worker_connections,id']]);
        try {
            $routing->create((int) $data['worker_connection_id']);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.cloudflare.routing.actions.tunnel-created-start-its-managed-connector-to'));
    }

    /**
     * Start or recover the known connector without exposing its credential.
     *
     * @param  CloudflareDeployment  $deployment  The scoped provider resource.
     * @param  CloudflareRouting  $routing  The owned-resource manager.
     * @return RedirectResponse The result notice.
     */
    public function start(CloudflareDeployment $deployment, CloudflareRouting $routing): RedirectResponse
    {
        try {
            $routing->start($deployment);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.cloudflare.routing.actions.managed-connector-started-public-reachability-is-checked'));
    }

    /**
     * Stop only this portal-managed connector.
     *
     * @param  CloudflareDeployment  $deployment  The owned tunnel.
     * @param  CloudflareRouting  $routing  The resource manager.
     * @return RedirectResponse The result notice.
     */
    public function stop(CloudflareDeployment $deployment, CloudflareRouting $routing): RedirectResponse
    {
        try {
            $routing->stop($deployment);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.cloudflare.routing.actions.managed-connector-stopped-manual-connectors-and-dns'));
    }

    /**
     * Add the portal's existing canonical hostname with verified origin TLS.
     *
     * @param  Request  $request  The explicit origin configuration.
     * @param  CloudflareDeployment  $deployment  The worker tunnel.
     * @param  CloudflareRouting  $routing  The resource manager.
     * @return RedirectResponse The result notice.
     */
    public function route(Request $request, CloudflareDeployment $deployment, CloudflareRouting $routing): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:portal'],
            'hostname' => ['required', 'string', 'max:253'],
            'origin' => ['required', 'url:http,https', 'max:2048'],
            'origin_server_name' => ['nullable', 'regex:/\A[a-zA-Z0-9.-]+\z/', 'max:253'],
            'ca_pool' => ['nullable', 'regex:~\A/[^\\x00-\\x1f]*\\.crt\z~', 'max:1024'],
        ]);
        try {
            $parts = parse_url($data['origin']);
            if ($data['hostname'] !== parse_url(config('app.url'), PHP_URL_HOST)
                || ! is_array($parts) || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment']) || ! in_array($parts['path'] ?? '', ['', '/'], true)
                || (($parts['scheme'] ?? null) === 'http' && ! in_array($parts['host'] ?? null, ['localhost', '127.0.0.1', '[::1]'], true))) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.routing.actions.use-the-configured-app-url-hostname-and'));
            }
            $options = array_filter(['originServerName' => $data['origin_server_name'] ?? null, 'caPool' => $data['ca_pool'] ?? null], fn ($value) => filled($value));
            $route = $routing->reserve($deployment, $data['hostname'], rtrim($data['origin'], '/'), 'portal', originRequest: $options);
            $routing->reconcile($route);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.cloudflare.routing.actions.portal-dns-and-tunnel-ingress-configured-check'));
    }

    /**
     * Retry an explicitly owned route after an uncertain provider response.
     *
     * @param  CloudflareRoute  $route  The reserved route.
     * @param  CloudflareRouting  $routing  The resource manager.
     * @return RedirectResponse The result notice.
     */
    public function retry(CloudflareRoute $route, CloudflareRouting $routing): RedirectResponse
    {
        if ($route->state !== 'error') {
            return back()->withErrors(['integration' => Copy::text('pages.shared.issues.outcomes.changed')]);
        }
        try {
            $route->kind === 'custom' ? $routing->reconcileCustomHost($route) : $routing->reconcile($route);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.cloudflare.routing.actions.owned-dns-and-ingress-reconciled'));
    }

    /**
     * Delete an owned route after an exact hostname confirmation.
     *
     * @param  Request  $request  The confirmation.
     * @param  CloudflareRoute  $route  The owned route.
     * @param  CloudflareRouting  $routing  The resource manager.
     * @return RedirectResponse The result notice.
     */
    public function remove(Request $request, CloudflareRoute $route, CloudflareRouting $routing): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        try {
            $routing->remove($route, $data['confirmation']);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.cloudflare.routing.actions.owned-dns-and-ingress-removed-the-site'));
    }

    /**
     * Delete an empty tunnel after confirmation.
     *
     * @param  Request  $request  The confirmation.
     * @param  CloudflareDeployment  $deployment  The owned tunnel.
     * @param  CloudflareRouting  $routing  The resource manager.
     * @return RedirectResponse The result notice.
     */
    public function destroy(Request $request, CloudflareDeployment $deployment, CloudflareRouting $routing): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        try {
            $routing->delete($deployment, $data['confirmation']);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.cloudflare.routing.actions.empty-managed-tunnel-deleted'));
    }

    /**
     * Check and fix a worker tunnel: settle an interrupted operation, then reconnect its connector, ingress and routes.
     *
     * @param  CloudflareDeployment  $deployment  The worker's recorded tunnel.
     * @param  CloudflareRouting  $routing  The resource manager.
     * @return RedirectResponse The result.
     */
    public function repair(CloudflareDeployment $deployment, CloudflareRouting $routing): RedirectResponse
    {
        try {
            $result = $routing->fix($deployment);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }
        $status = Copy::text('messages.cloudflare.routing.actions.fix.'.$result['outcome'], ['restored' => $result['restored']]);
        if ($result['failed'] > 0) {
            return back()->with('status', $status)->withErrors(['integration' => Copy::text('messages.cloudflare.routing.actions.tunnel-repair-partial', ['failed' => $result['failed']])]);
        }

        return back()->with('status', $status);
    }
}
