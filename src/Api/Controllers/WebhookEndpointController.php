<?php

namespace MM\Aeris\Api\Controllers;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Api\Models\WebhookDelivery;
use MM\Aeris\Api\Models\WebhookEndpoint;
use MM\Aeris\Api\Models\WebhookEvent;
use MM\Aeris\Api\Services\WebhookDeliveries;
use MM\Aeris\Api\Services\WebhookDestination;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use RuntimeException;

class WebhookEndpointController extends Controller
{
    /**
     * List webhook endpoints.
     *
     * @return View
     */
    public function index(): View
    {
        return view('aeris::webhooks.index', [
            'endpoints' => WebhookEndpoint::query()->orderBy('id')->get(),
            'events' => WebhookEndpoint::EVENTS,
        ]);
    }

    /**
     * Add an endpoint with a new signing secret.
     *
     * @param  Request  $request  URL, description and subscribed events.
     * @param  WebhookDestination  $destination  Public HTTPS destination validation.
     * @return RedirectResponse
     */
    public function store(Request $request, WebhookDestination $destination): RedirectResponse
    {
        $endpoint = new WebhookEndpoint($this->settings($request, $destination) + ['enabled' => true]);
        $endpoint->forceFill(['signing_secret' => self::newSecret()])->saveOrFail();

        return redirect()->route('settings.webhooks.show', $endpoint->id)->with('status', Copy::text('pages.settings.webhooks.created'));
    }

    /**
     * Show an endpoint with its recent deliveries.
     *
     * @param  int  $webhook  Endpoint identifier.
     * @return View
     */
    public function show(int $webhook): View
    {
        $endpoint = WebhookEndpoint::query()->findOrFail($webhook);
        $deliveries = WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint->id)->latest('created_at')->paginate(25);

        return view('aeris::webhooks.show', [
            'endpoint' => $endpoint,
            'deliveries' => $deliveries,
            'eventTypes' => WebhookEvent::query()->whereIn('id', $deliveries->pluck('webhook_event_id'))->pluck('type', 'id'),
            'events' => WebhookEndpoint::EVENTS,
        ]);
    }

    /**
     * Change an endpoint's URL, description, events or enabled state.
     *
     * @param  Request  $request  Complete settings, or only the enabled state.
     * @param  int  $webhook  Endpoint identifier.
     * @param  WebhookDestination  $destination  Public HTTPS destination validation.
     * @return RedirectResponse
     */
    public function update(Request $request, int $webhook, WebhookDestination $destination): RedirectResponse
    {
        $endpoint = WebhookEndpoint::query()->findOrFail($webhook);
        if ($request->has('url')) {
            $endpoint->update($this->settings($request, $destination) + ['enabled' => $request->boolean('enabled')]);

            return back()->with('status', Copy::text('pages.settings.webhooks.updated'));
        }
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $endpoint->update(['enabled' => (bool) $data['enabled']]);

        return back()->with('status', Copy::text('pages.settings.webhooks.'.($endpoint->enabled ? 'enabled-status' : 'disabled-status')));
    }

    /**
     * Return the signing secret for display, without caching it.
     *
     * @param  int  $webhook  Endpoint identifier.
     * @return JsonResponse
     */
    public function secret(int $webhook): JsonResponse
    {
        return response()->json(['secret' => WebhookEndpoint::query()->findOrFail($webhook)->signing_secret])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Replace the signing secret immediately.
     *
     * @param  Request  $request  Explicit confirmation.
     * @param  int  $webhook  Endpoint identifier.
     * @return RedirectResponse
     */
    public function roll(Request $request, int $webhook): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'accepted']]);
        DB::transaction(fn () => WebhookEndpoint::query()->lockForUpdate()->findOrFail($webhook)
            ->forceFill(['signing_secret' => self::newSecret()])->saveOrFail());

        return back()->with('status', Copy::text('pages.settings.webhooks.rolled'));
    }

    /**
     * Delete an endpoint and its delivery history.
     *
     * @param  Request  $request  Explicit confirmation.
     * @param  int  $webhook  Endpoint identifier.
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $webhook): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'accepted']]);
        WebhookEndpoint::query()->findOrFail($webhook)->deleteOrFail();

        return redirect()->route('settings.webhooks')->with('status', Copy::text('pages.settings.webhooks.deleted'));
    }

    /**
     * Queue a failed or cancelled delivery again.
     *
     * @param  int  $webhook  Endpoint identifier.
     * @param  string  $delivery  Delivery identifier.
     * @param  WebhookDeliveries  $deliveries  Delivery dispatcher.
     * @return RedirectResponse
     */
    public function retry(int $webhook, string $delivery, WebhookDeliveries $deliveries): RedirectResponse
    {
        $endpoint = WebhookEndpoint::query()->findOrFail($webhook);
        if (! $endpoint->enabled) {
            return back()->withErrors(['delivery' => Copy::text('pages.settings.webhooks.retry-disabled')]);
        }
        $retried = DB::transaction(function () use ($endpoint, $delivery): bool {
            $record = WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint->id)->lockForUpdate()->findOrFail($delivery);
            if (! in_array($record->state, ['failed', 'cancelled'], true)) {
                return false;
            }
            $record->update(['state' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'lease' => null,
                'leased_until' => null, 'started_at' => null, 'error' => null, 'http_status' => null]);

            return true;
        });
        if (! $retried) {
            return back()->withErrors(['delivery' => Copy::text('pages.settings.webhooks.retry-state')]);
        }
        try {
            $deliveries->dispatchDue();
        } catch (Exception $exception) {
            report($exception);
        }

        return back()->with('status', Copy::text('pages.settings.webhooks.retried'));
    }

    /**
     * Validate endpoint settings, refusing private or non-HTTPS destinations.
     *
     * @param  Request  $request  Endpoint form.
     * @param  WebhookDestination  $destination  Public HTTPS destination validation.
     * @return array{label: string, url: string, events: array<int, string>}
     */
    private function settings(Request $request, WebhookDestination $destination): array
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'label' => ['nullable', 'string', 'max:100'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string', 'distinct', Rule::in(WebhookEndpoint::EVENTS)],
        ]);
        try {
            $destination->options($data['url']);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['url' => $exception->getMessage()]);
        }

        return ['label' => (string) ($data['label'] ?? ''), 'url' => $data['url'],
            'events' => array_values(array_intersect(WebhookEndpoint::EVENTS, $data['events']))];
    }

    /**
     * Generate a signing secret.
     *
     * @return string
     */
    private static function newSecret(): string
    {
        return 'aeris_wh_'.bin2hex(random_bytes(32));
    }
}
