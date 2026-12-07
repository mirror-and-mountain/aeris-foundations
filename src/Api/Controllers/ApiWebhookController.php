<?php

namespace MM\Aeris\Api\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Models\WebhookDelivery;
use MM\Aeris\Api\Models\WebhookEndpoint;
use MM\Aeris\Api\Services\WebhookDeliveries;
use MM\Aeris\Api\Services\WebhookDestination;
use MM\Aeris\Http\Controllers\Controller;
use RuntimeException;

class ApiWebhookController extends Controller
{
    /**
     * List endpoint settings without revealing signing credentials or event payloads.
     *
     * @param  Request  $request  The webhooks-read request.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->query($request)->orderBy('id')->paginate(min(100, max(1, $request->integer('per_page', 50)))));
    }

    /**
     * Read one authorized endpoint without revealing its signing secret.
     *
     * @param  Request  $request  The webhooks-read request.
     * @param  int  $webhook  The endpoint identifier.
     * @return JsonResponse
     */
    public function show(Request $request, int $webhook): JsonResponse
    {
        return response()->json(['data' => $this->query($request)->findOrFail($webhook)]);
    }

    /**
     * Create an independently owned subscription and reveal its signing secret once.
     *
     * @param  Request  $request  The webhooks-write and sites-read request.
     * @param  WebhookDestination  $destination  The callback policy.
     * @return JsonResponse
     */
    public function store(Request $request, WebhookDestination $destination): JsonResponse
    {
        $this->requireSiteRead($request);
        $data = $this->settings($request, $destination, true);
        $token = $request->attributes->get(ApiToken::class);
        if ($token->organization_id !== null && array_key_exists('organization_id', $data)) {
            abort_unless((string) $data['organization_id'] === (string) $token->organization_id, 404);
        }
        $data['organization_id'] = $token->organization_id ?? $data['organization_id'] ?? null;
        if ($data['organization_id'] !== null) {
            $token->organizationsQuery()->findOrFail($data['organization_id']);
        }
        $secret = 'aeris_wh_'.bin2hex(random_bytes(32));
        $endpoint = new WebhookEndpoint($data + ['enabled' => true]);
        $endpoint->forceFill(['signing_secret' => $secret])->saveOrFail();

        return response()->json(['data' => $endpoint, 'secret' => $secret], 201)->header('Cache-Control', 'no-store');
    }

    /**
     * Change settings only within the existing immutable ownership boundary.
     *
     * @param  Request  $request  The webhooks-write and sites-read request.
     * @param  int  $webhook  The endpoint identifier.
     * @param  WebhookDestination  $destination  The callback policy.
     * @return JsonResponse
     */
    public function update(Request $request, int $webhook, WebhookDestination $destination): JsonResponse
    {
        $endpoint = $this->query($request)->findOrFail($webhook);
        $this->requireSiteRead($request);
        $data = $this->settings($request, $destination, false);
        $endpoint->update($data);

        return response()->json(['data' => $endpoint]);
    }

    /**
     * Rotate a signing credential without changing endpoint ownership or event selection.
     *
     * @param  Request  $request  The webhooks-write and sites-read request.
     * @param  int  $webhook  The endpoint identifier.
     * @return JsonResponse
     */
    public function rotate(Request $request, int $webhook): JsonResponse
    {
        $request->validate(['confirmation' => ['required', 'accepted']]);
        $this->requireSiteRead($request);
        $secret = 'aeris_wh_'.bin2hex(random_bytes(32));
        $endpoint = DB::transaction(function () use ($request, $webhook, $secret): WebhookEndpoint {
            $endpoint = $this->query($request)->lockForUpdate()->findOrFail($webhook);
            $endpoint->forceFill(['signing_secret' => $secret])->saveOrFail();

            return $endpoint;
        });

        return response()->json(['data' => $endpoint, 'secret' => $secret])->header('Cache-Control', 'no-store');
    }

    /**
     * Delete a confirmed endpoint and cancel its queued deliveries through cascading removal.
     *
     * @param  Request  $request  The webhooks-write request.
     * @param  int  $webhook  The endpoint identifier.
     * @return JsonResponse
     */
    public function destroy(Request $request, int $webhook): JsonResponse
    {
        $request->validate(['confirmation' => ['required', 'accepted']]);
        $this->query($request)->findOrFail($webhook)->deleteOrFail();

        return response()->json(['deleted' => true]);
    }

    /**
     * Inspect delivery outcomes without granting access to underlying site payloads.
     *
     * @param  Request  $request  The webhooks-read request.
     * @param  int  $webhook  The endpoint identifier.
     * @return JsonResponse
     */
    public function deliveries(Request $request, int $webhook): JsonResponse
    {
        $endpoint = $this->query($request)->findOrFail($webhook);

        return response()->json(WebhookDelivery::where('webhook_endpoint_id', $endpoint->id)
            ->select(['id', 'webhook_event_id', 'state', 'attempts', 'next_attempt_at', 'delivered_at', 'http_status', 'error', 'created_at'])
            ->latest('created_at')->paginate(min(100, max(1, $request->integer('per_page', 50)))));
    }

    /**
     * Requeue a failed delivery with the same stable event and delivery identifiers.
     *
     * @param  Request  $request  The webhooks-write and sites-read request.
     * @param  int  $webhook  The endpoint identifier.
     * @param  string  $delivery  The delivery UUID.
     * @return JsonResponse
     */
    public function retry(Request $request, int $webhook, string $delivery): JsonResponse
    {
        $this->requireSiteRead($request);
        $endpoint = $this->query($request)->findOrFail($webhook);
        abort_unless($endpoint->enabled, 409, 'Enable this webhook before retrying deliveries.');
        DB::transaction(function () use ($endpoint, $delivery): void {
            $record = WebhookDelivery::where('webhook_endpoint_id', $endpoint->id)->lockForUpdate()->findOrFail($delivery);
            abort_unless(in_array($record->state, ['failed', 'cancelled'], true), 409, 'Only failed or cancelled deliveries can be retried.');
            $record->update(['state' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(),
                'lease' => null, 'leased_until' => null, 'started_at' => null, 'error' => null]);
        });
        app(WebhookDeliveries::class)->dispatchDue();

        return response()->json(['data' => ['id' => $delivery, 'state' => 'pending']], 202);
    }

    /**
     * Restrict subscription management to the credential's owner.
     *
     * @param  Request  $request  The independent API request.
     * @return Builder<WebhookEndpoint>
     */
    private function query(Request $request): Builder
    {
        $token = $request->attributes->get(ApiToken::class);

        return WebhookEndpoint::query()->when($token->organization_id !== null,
            fn (Builder $query) => $query->where('organization_id', $token->organization_id));
    }

    /**
     * Prevent webhook management from implicitly granting site-data access.
     *
     * @param  Request  $request  The independent API request.
     * @return void
     */
    private function requireSiteRead(Request $request): void
    {
        abort_unless($request->attributes->get(ApiToken::class)->allows('sites:read'), 403, 'Site read permission is required to configure site-event delivery.');
    }

    /**
     * Validate the callback and event filters without issuing an HTTP request.
     *
     * @param  Request  $request  The endpoint settings request.
     * @param  WebhookDestination  $destination  The callback policy.
     * @param  bool  $creating  Whether ownership may be specified.
     * @return array<string, mixed>
     */
    private function settings(Request $request, WebhookDestination $destination, bool $creating): array
    {
        $presence = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'label' => [$presence, 'string', 'max:100'], 'url' => [$presence, 'string', 'max:2048'],
            'events' => [$presence, 'array', 'min:1'], 'events.*' => ['required', 'string', 'distinct', Rule::in(WebhookEndpoint::EVENTS)],
            'enabled' => ['sometimes', 'boolean'],
            ...($creating ? ['organization_id' => ['nullable', 'integer', 'min:1']] : []),
        ]);
        if (isset($data['url'])) {
            try {
                $destination->options($data['url']);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['url' => $exception->getMessage()]);
            }
        }

        return $data;
    }
}
