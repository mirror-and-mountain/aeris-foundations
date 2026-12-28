<?php

namespace MM\Aeris\Features\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\CustomerPortal\ServiceTypes\WebHosting;
use MM\Aeris\Features\Feature;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\FeatureSettings;
use MM\Aeris\Features\Scope;
use MM\Aeris\Features\ServiceType;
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
     * @param  string  $organization  Organization identifier.
     * @param  string  $feature  Registered feature.
     * @param  string  $page  Registered page.
     * @return View
     */
    public function showOrganization(Request $request, string $organization, string $feature, string $page): View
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
    public function edit(Request $request, string $feature): View|RedirectResponse
    {
        $features = app(Features::class);
        if (isset($features->all()[$feature]) && app(FeatureSettings::class)->definitions($features->get($feature)) === []
            && ($type = $this->serviceTypesWithSettings($features->get($feature))[0] ?? null) !== null) {
            return redirect()->route('settings.extensions.services.edit', [$feature, $type->id]);
        }

        return $this->settings($request, $feature);
    }

    /**
     * Show the operator settings that apply to one of a feature's service types.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $feature  Registered feature.
     * @param  string  $serviceType  Service type identifier.
     * @return View
     */
    public function editService(Request $request, string $feature, string $serviceType): View
    {
        [$definition, $type] = $this->serviceConfiguration($request, $feature, $serviceType);
        $settings = app(FeatureSettings::class);

        return view('aeris::features.settings', ['feature' => $definition, 'serviceType' => $type, 'organization' => null,
            'fields' => $settings->serviceDefinitions($type), 'values' => $settings->serviceValues($type),
            'tabs' => $this->settingsTabs($definition, $type)]);
    }

    /**
     * Save the operator settings of one service type.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $feature  Registered feature.
     * @param  string  $serviceType  Service type identifier.
     * @return RedirectResponse
     */
    public function updateService(Request $request, string $feature, string $serviceType): RedirectResponse
    {
        [, $type] = $this->serviceConfiguration($request, $feature, $serviceType);
        if ($type->id === WebHosting::ID && ! app(Features::class)->enabled('aeris.web-hosting')) {
            foreach (app(ApplicationRegistry::class)->ids() as $application) {
                $key = 'feature_settings.'.WebHosting::applicationSetting($application);
                if ($request->boolean($key)) {
                    throw ValidationException::withMessages([$key => Copy::text('pages.services.web-hosting.portal-required')]);
                }
            }
        }
        app(FeatureSettings::class)->saveService($type, $request);

        return redirect()->route('settings.extensions.services.edit', [$feature, $type->id])
            ->with('status', Copy::text('pages.features.settings-saved'));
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
     * @param  string  $organization  Organization identifier.
     * @param  string  $feature  Registered feature.
     * @return View
     */
    public function editOrganization(Request $request, string $organization, string $feature): View
    {
        return $this->settings($request, $feature, Models::organization()::findOrFail($organization));
    }

    /**
     * Save declared settings without accepting another scope's fields.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $organization  Organization identifier.
     * @param  string  $feature  Registered feature.
     * @return RedirectResponse
     */
    public function updateOrganization(Request $request, string $organization, string $feature): RedirectResponse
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
            'values' => $settings->values($definition, $organization), 'organization' => $organization, 'serviceType' => null,
            'tabs' => $organization === null ? $this->settingsTabs($definition) : []]);
    }

    /**
     * Authorize operator configuration of an enabled feature's service type.
     *
     * @param  Request  $request  Authenticated request.
     * @param  string  $feature  Registered feature.
     * @param  string  $serviceType  Service type identifier.
     * @return array{0: Feature, 1: ServiceType}
     */
    private function serviceConfiguration(Request $request, string $feature, string $serviceType): array
    {
        $features = app(Features::class);
        abort_unless(isset($features->all()[$feature]) && $features->enabled($feature), 404);
        abort_unless($features->allowed(Scope::Operator, $request), 403);
        $definition = $features->get($feature);
        $type = collect($this->serviceTypesWithSettings($definition))->firstWhere('id', $serviceType);
        abort_if($type === null, 404);

        return [$definition, $type];
    }

    /**
     * List a feature's service types that declare operator settings.
     *
     * @param  Feature  $feature  Registered feature.
     * @return array<int, ServiceType>
     */
    private function serviceTypesWithSettings(Feature $feature): array
    {
        return array_values(array_filter($feature->serviceTypes, fn (ServiceType $type): bool => $type->settings !== []));
    }

    /**
     * Build the general and per-service settings tabs; a single tab is not shown.
     *
     * @param  Feature  $feature  Registered feature.
     * @param  ServiceType|null  $current  Selected service type, or the feature's general settings.
     * @return array<int, array{label: string, href: string, current: bool}>
     */
    private function settingsTabs(Feature $feature, ?ServiceType $current = null): array
    {
        $types = app(Features::class)->enabled($feature->id) ? $this->serviceTypesWithSettings($feature) : [];
        if ($types === []) {
            return [];
        }
        $tabs = app(FeatureSettings::class)->definitions($feature) === [] ? [] : [[
            'label' => Copy::text('pages.features.settings-general'),
            'href' => route('settings.extensions.edit', $feature->id),
            'current' => $current === null,
        ]];
        foreach ($types as $type) {
            $tabs[] = ['label' => $type->title, 'href' => route('settings.extensions.services.edit', [$feature->id, $type->id]),
                'current' => $current?->id === $type->id];
        }

        return count($tabs) > 1 ? $tabs : [];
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
        abort_if($feature === 'aeris.customer-services' && ! $features->enabled($feature), 404);
        abort_unless($features->allowed($organization === null ? Scope::Operator : Scope::Organization, $request, $organization), 403);
        $definition = $features->get($feature);
        abort_if(app(FeatureSettings::class)->definitions($definition, $organization) === [], 404);

        return $definition;
    }
}
