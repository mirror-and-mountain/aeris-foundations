<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureIdentity;
use MM\Aeris\Workers\Services\InfrastructureEvents;
use RuntimeException;
use stdClass;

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

        return response()->json(['contract_version' => 1, 'events' => true, 'enrollment' => false])
            ->header('Cache-Control', 'no-store');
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
            && Schema::hasColumn('infrastructure_runs', 'operation'), 503, 'Provisioning migrations are required.');
        try {
            return app(InfrastructureIdentity::class)->authenticate($request->bearerToken() ?? '');
        } catch (RuntimeException $exception) {
            abort($exception->getCode() === 503 ? 503 : 401, $exception->getMessage());
        }
    }
}
