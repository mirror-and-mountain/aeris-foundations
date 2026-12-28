<?php

namespace MM\Aeris\CustomerPortal\ServiceTypes;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\Applications\Contracts\HostedApplication;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\FeatureSettings;
use MM\Aeris\Features\ServiceType;
use MM\Aeris\Features\Setting;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Models\WorkerPool;
use Throwable;

class WebHosting
{
    public const ID = 'web-hosting';

    /**
     * Describe Web Hosting plans: environment sizes and included custom domains.
     *
     * @return ServiceType
     */
    public static function definition(): ServiceType
    {
        return new ServiceType(self::ID, Copy::text('pages.services.web-hosting.title'),
            Copy::text('pages.services.web-hosting.plans'), Copy::text('pages.services.web-hosting.plan'),
            Copy::text('pages.services.web-hosting.prefix'), 'aeris::customer.partials.web-hosting-plan-fields',
            fn (Request $request): array => self::validate($request),
            fn (array $terms): string => self::describe($terms),
            fn (PortalPlan $plan): array => self::summary($plan),
            fn (): array => ['sizes' => EnvironmentSizes::options(), 'environments' => ResourcePlans::ENVIRONMENTS,
                'providerSizes' => self::providerSizes(),
                'locations' => Location::orderBy('name')->get(),
                'applications' => app(ApplicationRegistry::class)->all(), 'offeredApplications' => self::offeredApplications(),
                'workerPools' => WorkerPool::get(['id', 'name', 'enabled', 'provider_size_id', 'location_id'])],
            [
                ...self::applicationSettings(),
                new Setting('retention_days', Copy::text('pages.services.web-hosting.retention-days'), ['required', 'integer', 'min:1', 'max:365'],
                    default: 30, type: 'number', help: Copy::text('pages.services.web-hosting.retention-days-help')),
            ], 'customer-services.web-hosting.create',
            fn (): bool => app(Features::class)->enabled('aeris.web-hosting') && self::offeredApplications() !== []);
    }

    /**
     * Name the service setting that offers one application to customers.
     *
     * @param  string  $application  Registered application ID.
     * @return string
     */
    public static function applicationSetting(string $application): string
    {
        return 'application_'.$application;
    }

    /**
     * List registered applications currently offered to customers.
     *
     * @return array<int, string>
     */
    public static function offeredApplications(): array
    {
        $values = app(FeatureSettings::class)->serviceValues(self::definition());

        return array_values(array_filter(app(ApplicationRegistry::class)->ids(),
            fn (string $id): bool => ($values[self::applicationSetting($id)] ?? false) === true));
    }

    /**
     * Declare one customer availability toggle per registered application.
     *
     * @return array<int, Setting>
     */
    private static function applicationSettings(): array
    {
        return array_values(array_map(fn (HostedApplication $application): Setting => new Setting(
            self::applicationSetting($application->id()), $application->hostingLabel(), ['boolean'], default: false, type: 'checkbox',
            help: Copy::text('pages.services.web-hosting.application-help', ['application' => $application->label()])),
            app(ApplicationRegistry::class)->all()));
    }

    /**
     * Validate each chosen current size and the environments that include a custom domain.
     *
     * @param  Request  $request  Plan form input.
     * @return array{environments: array<string, string>, included_domains: array<int, string>, applications: array<int, string>, includes_analytics: bool, provider_size_id: int, location_ids: array<int, int>}
     */
    public static function validate(Request $request): array
    {
        self::requireProviderSizesSchema();
        $data = $request->validate([
            'provider_size_id' => ['required', 'integer', Rule::exists('provider_sizes', 'id')],
            'location_ids' => ['required', 'array', 'min:1', 'max:100'],
            'location_ids.*' => ['required', 'integer', 'distinct', Rule::exists('locations', 'id')],
            'applications' => ['required', 'array', 'min:1'],
            'applications.*' => ['required', 'string', 'distinct', Rule::in(app(ApplicationRegistry::class)->ids())],
            'environments' => ['required', 'array:development,staging,production'],
            'environments.*' => ['nullable', 'string', 'max:64'],
            'domain_enabled' => ['sometimes', 'array:development,staging,production'],
            'domain_enabled.*' => ['required', 'boolean'],
            'domain_prices' => ['prohibited'],
            'includes_analytics' => ['sometimes', 'boolean'],
        ], [
            'applications.required' => Copy::text('messages.plans.application-required'),
            'applications.min' => Copy::text('messages.plans.application-required'),
        ]);
        $environments = array_filter($data['environments'], fn ($id) => filled($id));
        if ($environments === []) {
            throw ValidationException::withMessages(['environments' => Copy::text('messages.plans.environment-required')]);
        }
        if (! isset($environments['production'])) {
            throw ValidationException::withMessages(['environments.production' => Copy::text('messages.plans.production-required')]);
        }
        foreach ($environments as $environment => $id) {
            EnvironmentSizes::find($environment, $id);
        }
        $includedDomains = [];
        foreach ($data['domain_enabled'] ?? [] as $environment => $enabled) {
            if (! $enabled) {
                continue;
            }
            if (! isset($environments[$environment])) {
                throw ValidationException::withMessages(["domain_enabled.$environment" => Copy::text('messages.plans.domain-needs-size')]);
            }
            $includedDomains[] = $environment;
        }

        return ['environments' => $environments, 'included_domains' => $includedDomains,
            'applications' => array_values(array_intersect(app(ApplicationRegistry::class)->ids(), $data['applications'])),
            'includes_analytics' => (bool) ($data['includes_analytics'] ?? false),
            'provider_size_id' => (int) $data['provider_size_id'], 'location_ids' => array_map('intval', $data['location_ids'])];
    }

    /**
     * List provider sizes for plan association.
     *
     * @return Collection<int, object>
     */
    private static function providerSizes(): Collection
    {
        self::requireProviderSizesSchema();

        return DB::table('provider_sizes')->orderBy('provider')->orderBy('name')->get();
    }

    /**
     * Report a required migration before accessing provider size data.
     *
     * @return void
     */
    private static function requireProviderSizesSchema(): void
    {
        if (! Schema::hasTable('provider_sizes') || ! Schema::hasColumn('portal_plans', 'provider_size_id')) {
            abort(response(Copy::text('pages.provider-sizes.migration-required'), 503)
                ->header('Content-Type', 'text/plain; charset=UTF-8'));
        }
    }

    /**
     * Describe included environment sizes and domains for the Stripe product.
     *
     * @param  array<string, mixed>  $terms  Plan attributes.
     * @return string
     */
    public static function describe(array $terms): string
    {
        $registry = app(ApplicationRegistry::class);
        $applications = array_map(fn (string $id): string => $registry->has($id) ? $registry->find($id)->label() : $id,
            $terms['applications'] ?? []);
        $parts = $applications === [] ? [] : [implode(' / ', $applications)];
        foreach ($terms['environments'] ?? [] as $environment => $id) {
            try {
                $name = EnvironmentSizes::find($environment, $id)['name'];
            } catch (Throwable) {
                $name = (string) $id;
            }
            $parts[] = ucfirst($environment).': '.$name
                .(in_array($environment, $terms['included_domains'] ?? [], true) ? ' with custom domain' : '');
        }
        if (($terms['includes_analytics'] ?? false) === true) {
            $parts[] = 'Analytics';
        }

        return mb_substr(implode(', ', $parts), 0, 500);
    }

    /**
     * List the server, locations and each included environment's size for the plan table.
     *
     * @param  PortalPlan  $plan  Plan record.
     * @return array<int, string>
     */
    public static function summary(PortalPlan $plan): array
    {
        $lines = [];
        if ($plan->providerSize !== null) {
            $lines[] = Copy::text('pages.worker-pools.server-types.'.$plan->providerSize->usage).' — '.$plan->providerSize->name;
        }
        if ($plan->locations->isNotEmpty()) {
            $lines[] = $plan->locations->pluck('name')->implode(', ');
        }
        $registry = app(ApplicationRegistry::class);
        if ($plan->allowedApplications() !== []) {
            $lines[] = implode(', ', array_map(fn (string $id): string => $registry->find($id)->label(), $plan->allowedApplications()));
        }
        foreach ($plan->environments ?? [] as $environment => $size) {
            $lines[] = ucfirst($environment).': '.$size;
        }
        if ($plan->includes_analytics) {
            $lines[] = Copy::text('pages.services.web-hosting.analytics-included');
        }

        return $lines;
    }
}
