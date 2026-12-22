<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Services\WorkerPools;

class LocationController extends Controller
{
    /**
     * List the locations customers can choose and what relies on each one.
     *
     * @return View
     */
    public function index(): View
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $locations = Location::orderBy('name')->get();

        return view('aeris::workers.locations', ['locations' => $locations,
            'usage' => $locations->mapWithKeys(fn (Location $location): array => [$location->id => $location->usage()])]);
    }

    /**
     * Add a location.
     *
     * @param  Request  $request  Location name.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        Location::create($this->validated($request));

        return to_route('infrastructure.locations.index')->with('status', Copy::text('messages.locations.saved'));
    }

    /**
     * Rename a location; customers see the new name on plans and sites.
     *
     * @param  Request  $request  Location name.
     * @param  Location  $location  Location to rename.
     * @return RedirectResponse
     */
    public function update(Request $request, Location $location): RedirectResponse
    {
        $location->update($this->validated($request, $location));

        return to_route('infrastructure.locations.index')->with('status', Copy::text('messages.locations.saved'));
    }

    /**
     * Delete a location that no connector, pool or plan uses.
     *
     * @param  Location  $location  Location to delete.
     * @return RedirectResponse
     */
    public function destroy(Location $location): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        DB::transaction(function () use ($location): void {
            $current = Location::lockForUpdate()->findOrFail($location->id);
            if (array_sum($current->usage()) > 0) {
                throw ValidationException::withMessages(['location' => Copy::text('messages.locations.in-use')]);
            }
            $current->deleteOrFail();
        });

        return to_route('infrastructure.locations.index')->with('status', Copy::text('messages.locations.deleted'));
    }

    /**
     * Validate a unique location name.
     *
     * @param  Request  $request  Operator input.
     * @param  Location|null  $location  Location being renamed.
     * @return array{name: string}
     */
    private function validated(Request $request, ?Location $location = null): array
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);

        return $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('locations', 'name')->ignore($location?->id)]]);
    }
}
