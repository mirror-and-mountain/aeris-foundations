<?php

namespace MM\Aeris\Features\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use MM\Aeris\Features\Feature;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\FeatureSettings;
use MM\Aeris\Features\Scope;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class FeatureController extends Controller
{
    /**
     * Render an authorized operator extension page.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $feature  Registered feature.
     * @param  string  $page  Registered page.
     * @return View
     */
    public function show(Request $request, string $feature, string $page): View
    {
        return $this->page($request, $feature, $page);
    }

    /**
     * Render an authorized organization extension page.
     *
     * @param  Request  $request  Authenticated request.
     * @param  int  $organization  Organization identifier.
     * @param  string  $feature  Registered feature.
     * @param  string  $page  Registered page.
     * @return View
     */
    public function showOrganization(Request $request, int $organization, string $feature, string $page): View
    {
        return $this->page($request, $feature, $page, Models::organization()::findOrFail($organization));
    }

    /**
     * Show operator settings, including configuration for disabled features.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $feature  Registered feature.
     * @return View
     */
    public function edit(Request $request, string $feature): View
    {
        return $this->settings($request, $feature);
    }

    /**
     * Save declared operator settings.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $feature  Registered feature.
     * @return RedirectResponse
     */
    public function update(Request $request, string $feature): RedirectResponse
    {
        app(FeatureSettings::class)->save($this->configuration($request, $feature), $request);

        return redirect()->route('settings.extensions.edit', $feature)->with('status', Copy::text('pages.features.settings-saved'));
    }

    /**
     * Show settings belonging only to the selected organization.
     *
     * @param  Request  $request  Authenticated request.
     * @param  int  $organization  Organization identifier.
     * @param  string  $feature  Registered feature.
     * @return View
     */
    public function editOrganization(Request $request, int $organization, string $feature): View
    {
        return $this->settings($request, $feature, Models::organization()::findOrFail($organization));
    }

    /**
     * Save declared settings without accepting another scope's fields.
     *
     * @param  Request  $request  Authenticated request.
     * @param  int  $organization  Organization identifier.
     * @param  string  $feature  Registered feature.
     * @return RedirectResponse
     */
    public function updateOrganization(Request $request, int $organization, string $feature): RedirectResponse
    {
        $organization = Models::organization()::findOrFail($organization);
        app(FeatureSettings::class)->save($this->configuration($request, $feature, $organization), $request, $organization);

        return redirect()->route('organizations.extensions.settings', ['organization' => $organization, 'feature' => $feature])
            ->with('status', Copy::text('pages.features.settings-saved'));
    }

    /**
     * Resolve data only after feature, scope and page authorization.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $feature  Feature identifier.
     * @param  string  $page  Page identifier.
     * @param  Organization|null  $organization  Explicit scope.
     * @return View
     */
    private function page(Request $request, string $feature, string $page, ?Organization $organization = null): View
    {
        $features = app(Features::class);
        abort_unless(isset($features->all()[$feature]) && $features->enabled($feature), 404);
        $definition = $features->get($feature);
        $candidate = collect($definition->pages)->firstWhere('id', $page);
        abort_unless($candidate !== null && $candidate->route === null, 404);
        abort_unless($features->visible($candidate, $request, $organization), 403);
        $data = $candidate->data === null ? [] : ($candidate->data)($request, $organization);
        if (! is_array($data)) {
            throw new InvalidArgumentException('Aeris page data must be an array.');
        }

        return view('aeris::features.page', ['feature' => $definition, 'page' => $candidate, 'organization' => $organization, 'data' => $data]);
    }

    /**
     * Authorize configuration independently of a feature's enabled state.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $feature  Registered feature.
     * @param  Organization|null  $organization  Explicit scope.
     * @return View
     */
    private function settings(Request $request, string $feature, ?Organization $organization = null): View
    {
        $definition = $this->configuration($request, $feature, $organization);
        $settings = app(FeatureSettings::class);

        return view('aeris::features.settings', ['feature' => $definition, 'fields' => $settings->definitions($definition, $organization),
            'values' => $settings->values($definition, $organization), 'organization' => $organization]);
    }

    /**
     * Check configuration authorization without reading or rendering saved secrets.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $feature  Registered feature.
     * @param  Organization|null  $organization  Explicit scope.
     * @return Feature
     */
    private function configuration(Request $request, string $feature, ?Organization $organization = null): Feature
    {
        $features = app(Features::class);
        abort_unless(isset($features->all()[$feature]), 404);
        abort_if($feature === 'aeris.customer-portals' && ! $features->enabled($feature), 404);
        abort_unless($features->allowed($organization === null ? Scope::Operator : Scope::Organization, $request, $organization), 403);
        $definition = $features->get($feature);
        abort_if(app(FeatureSettings::class)->definitions($definition, $organization) === [], 404);

        return $definition;
    }
}
