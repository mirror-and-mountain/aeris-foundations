<?php

namespace MM\Aeris\Demos\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Demos\Exceptions\DemoCredentialsUnavailable;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Demos\Services\DemoCredentials;
use MM\Aeris\Demos\Services\DemoRequests;
use MM\Aeris\Http\Controllers\Controller;

class DemoApiController extends Controller
{
    /**
     * Reserve a token-owned demo using the caller's retry identity.
     *
     * @param  Request  $request  Authenticated request with an Idempotency-Key header.
     * @param  DemoRequests  $requests  Durable reservation gateway.
     * @return JsonResponse The reserved request and current status.
     */
    public function store(Request $request, DemoRequests $requests): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || $key === '') {
            throw ValidationException::withMessages(['idempotency_key' => 'An Idempotency-Key header is required.']);
        }
        $demo = $requests->reserve($this->token($request), $key);

        return response()->json(['data' => $this->resource($demo)],
            in_array($demo->state, ['queued', 'running'], true) ? 202 : 200);
    }

    /**
     * Return status only to the token that requested the demo.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $demo  Demo request UUID.
     * @return JsonResponse The current safe status.
     */
    public function show(Request $request, string $demo): JsonResponse
    {
        return response()->json(['data' => $this->resource($this->owned($request, $demo))]);
    }

    /**
     * Deliver the administrator credentials once after confirmed readiness.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $demo  Demo request UUID.
     * @param  DemoCredentials  $credentials  One-time credential gateway.
     * @return JsonResponse The private administrator credentials.
     */
    public function claim(Request $request, string $demo, DemoCredentials $credentials): JsonResponse
    {
        $record = $this->owned($request, $demo);
        abort_unless($record->state === 'ready' && $record->expires_at !== null && $record->expires_at->isFuture(),
            409, 'Demo credentials are unavailable or the demo has expired.');
        try {
            $result = $credentials->claim($record->id, $this->token($request));
        } catch (DemoCredentialsUnavailable|ModelNotFoundException) {
            abort(409, 'Demo credentials are unavailable or have already been claimed.');
        }

        return response()->json(['data' => $result]);
    }

    /**
     * Resolve the authenticated token without accepting browser credentials.
     *
     * @param  Request  $request  Authenticated request.
     * @return ApiToken The portal token.
     */
    private function token(Request $request): ApiToken
    {
        $token = $request->attributes->get(ApiToken::class);
        abort_unless($token instanceof ApiToken && $token->organization_id === null, 403);

        return $token;
    }

    /**
     * Find a request only within the issuing token's ownership boundary.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $id  Demo request UUID.
     * @return DemoRequest The owned request.
     */
    private function owned(Request $request, string $id): DemoRequest
    {
        return DemoRequest::where('api_token_id', $this->token($request)->id)->findOrFail($id);
    }

    /**
     * Expose progress without internal worker, backup or credential data.
     *
     * @param  DemoRequest  $demo  Owned demo request.
     * @return array<string, mixed> Public status.
     */
    private function resource(DemoRequest $demo): array
    {
        $expired = $demo->state === 'ready' && $demo->expires_at !== null && ! $demo->expires_at->isFuture();

        return [
            'id' => $demo->id,
            'state' => $expired ? 'expired' : $demo->state,
            'phase' => $demo->phase,
            'error' => $demo->error,
            'url' => $demo->state === 'ready' && ! $expired ? $demo->url : null,
            'expires_at' => $demo->expires_at,
            'created_at' => $demo->created_at,
            'updated_at' => $demo->updated_at,
        ];
    }
}
