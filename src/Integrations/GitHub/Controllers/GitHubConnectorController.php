<?php

namespace MM\Aeris\Integrations\GitHub\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureActions;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Services\WorkerPools;

class GitHubConnectorController extends Controller
{
    /**
     * Add a connector target.
     *
     * @param  Request  $request  Operator input.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        $this->requireSchema();
        DB::table('provisioning_connectors')->insert($this->validated($request) + [
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return to_route('settings.integrations.github')->with('status', Copy::text('pages.integrations.github.connectors.saved'));
    }

    /**
     * Change a connector target; runs already dispatched keep their recorded target.
     *
     * @param  Request  $request  Operator input.
     * @param  int  $connector  Connector ID.
     * @return RedirectResponse
     */
    public function update(Request $request, int $connector): RedirectResponse
    {
        $this->requireSchema();
        abort_unless(DB::table('provisioning_connectors')->where('id', $connector)->exists(), 404);
        DB::table('provisioning_connectors')->where('id', $connector)->update($this->validated($request, $connector) + [
            'check_status' => null, 'check_visibility' => null, 'checked_at' => null, 'updated_at' => now(),
        ]);

        return to_route('settings.integrations.github')->with('status', Copy::text('pages.integrations.github.connectors.saved'));
    }

    /**
     * Remove a connector that is neither the default nor used by a profile.
     *
     * @param  int  $connector  Connector ID.
     * @return RedirectResponse
     */
    public function destroy(int $connector): RedirectResponse
    {
        $this->requireSchema();
        DB::transaction(function () use ($connector): void {
            abort_unless(DB::table('provisioning_connectors')->where('id', $connector)->lockForUpdate()->exists(), 404);
            $default = Integration::where('provider', 'github')->lockForUpdate()->first()?->settings['default_connector_id'] ?? null;
            if ((int) $default === $connector || DB::table('provisioning_profiles')->where('provisioning_connector_id', $connector)->exists()) {
                throw ValidationException::withMessages(['connector' => Copy::text('pages.integrations.github.connectors.in-use')]);
            }
            DB::table('provisioning_connectors')->where('id', $connector)->delete();
        });

        return to_route('settings.integrations.github')->with('status', Copy::text('pages.integrations.github.connectors.deleted'));
    }

    /**
     * Confirm the GitHub App can read the repository and workflow without dispatching it.
     *
     * @param  int  $connector  Connector ID.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @return RedirectResponse
     */
    public function check(int $connector, InfrastructureActions $github): RedirectResponse
    {
        $this->requireSchema();
        $row = DB::table('provisioning_connectors')->where('id', $connector)->first();
        abort_unless($row, 404);
        $result = $github->check($github->target($row));
        DB::table('provisioning_connectors')->where('id', $connector)->where('updated_at', $row->updated_at)->update([
            'check_status' => $result['status'], 'check_visibility' => $result['visibility'], 'checked_at' => now(),
        ]);

        return to_route('settings.integrations.github')->with([
            'status' => Copy::text('pages.integrations.github.connectors.checks.'.$result['status']),
            'status_type' => $result['status'] === 'ready' ? 'success' : 'warning',
        ]);
    }

    /**
     * Validate a connector target without accepting URLs or secrets.
     *
     * @param  Request  $request  Operator input.
     * @param  int|null  $ignore  Connector ID being edited.
     * @return array<string, string|null>
     */
    private function validated(Request $request, ?int $ignore = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('provisioning_connectors', 'name')->ignore($ignore)],
            'repository' => ['required', 'string', 'max:200'],
            'workflow' => ['required', 'string', 'max:255'],
            'ref' => ['required', 'string', 'max:255'],
            'environment' => ['required', 'string', 'max:255'],
            'installation_id' => ['nullable', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
        ]);
        if (! InfrastructureActions::valid($data)) {
            throw ValidationException::withMessages(['repository' => Copy::text('pages.integrations.github.connectors.invalid')]);
        }

        return [
            'name' => $data['name'], 'repository' => $data['repository'], 'workflow' => $data['workflow'],
            'ref' => $data['ref'], 'environment' => $data['environment'],
            'installation_id' => ($data['installation_id'] ?? '') === '' ? null : $data['installation_id'],
        ];
    }

    /**
     * Require enabled pools and the connector schema.
     *
     * @return void
     */
    private function requireSchema(): void
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        if (! Schema::hasTable('provisioning_connectors')) {
            abort(response(Copy::text('pages.provisioning-profiles.migration-required'), 503)->header('Content-Type', 'text/plain; charset=UTF-8'));
        }
    }
}
