<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Services\WebhookEvents;

abstract class Controller
{
    /**
     * Return a mutation result without creating a session for API credentials.
     *
     * @param  Request  $request  The browser or independent API request.
     * @param  string  $message  The confirmed operation result.
     * @param  string|null  $url  The existing browser redirect, or the previous page.
     * @param  array<string, mixed>|null  $data  Explicitly serialized public API fields.
     * @param  int  $status  The API success status.
     * @return RedirectResponse|JsonResponse
     */
    protected function mutationSuccess(Request $request, string $message, ?string $url = null, ?array $data = null, int $status = 200): RedirectResponse|JsonResponse
    {
        if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
            return response()->json(['message' => $message] + ($data === null ? [] : ['data' => $data]), $status);
        }

        return ($url === null ? back() : redirect()->to($url))->with('status', $message);
    }

    /**
     * Preserve uncertain-operation errors rather than turning a redirect into API success.
     *
     * @param  Request  $request  The browser or independent API request.
     * @param  array<string, string>  $errors  The existing actionable error messages.
     * @param  string|null  $url  The existing browser error destination.
     * @return RedirectResponse|JsonResponse
     */
    protected function mutationError(Request $request, array $errors, ?string $url = null): RedirectResponse|JsonResponse
    {
        if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
            $site = $request->attributes->get(ApiToken::class)->sitesQuery()->find($request->route('site'));
            $environment = $request->route('environment') === null
                ? $site?->rootEnvironment
                : $site?->environments()->find($request->route('environment'));
            if ($environment && ($environment->worker_action_pending || $environment->worker_deletion_pending)) {
                app(WebhookEvents::class)->record($environment, 'environment.operation_unconfirmed', $environment->worker_action_pending);
            }

            return response()->json(['message' => reset($errors), 'errors' => array_map(fn (string $error) => [$error], $errors)], 409);
        }

        return ($url === null ? back() : redirect()->to($url))->withErrors($errors);
    }
}
