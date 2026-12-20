<?php

namespace MM\Aeris\CustomerPortal\ServiceTypes;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\FeatureSettings;
use MM\Aeris\Features\ServiceType;
use MM\Aeris\Features\Setting;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\WorkerPools;
use Throwable;

class WordPressHosting
{
    public const ID = 'wordpress-hosting';

    /**
     * Describe WordPress Hosting plans: environment sizes and included custom domains.
     *
     * @return ServiceType
     */
    public static function definition(): ServiceType
    {
        return new ServiceType(self::ID, Copy::text('pages.services.wordpress-hosting.title'),
            Copy::text('pages.services.wordpress-hosting.plans'), Copy::text('pages.services.wordpress-hosting.plan'),
            Copy::text('pages.services.wordpress-hosting.prefix'), 'aeris::customer.partials.wordpress-hosting-plan-fields',
            fn (Request $request): array => self::validate($request),
            fn (array $terms): string => self::describe($terms),
            fn (PortalPlan $plan): array => self::summary($plan),
            fn (): array => ['sizes' => EnvironmentSizes::options(), 'environments' => ResourcePlans::ENVIRONMENTS,
                'providerSizes' => self::providerSizes(),
                'workerPoolsEnabled' => app(WorkerPools::class)->enabled(),
                'workerPools' => app(WorkerPools::class)->enabled() ? WorkerPool::where('enabled', true)->orderBy('name')->get() : collect()],
            [
                new Setting('enabled', Copy::text('pages.services.wordpress-hosting.customer-enabled'), ['boolean'],
                    default: false, type: 'checkbox', help: Copy::text('pages.services.wordpress-hosting.customer-enabled-help')),
                new Setting('retention_days', Copy::text('pages.services.wordpress-hosting.retention-days'), ['required', 'integer', 'min:1', 'max:365'],
                    default: 30, type: 'number', help: Copy::text('pages.services.wordpress-hosting.retention-days-help')),
            ], 'customer-services.wordpress-hosting.create',
            fn (): bool => app(Features::class)->enabled('aeris.wordpress-hosting')
                && app(FeatureSettings::class)->serviceValues(self::definition())['enabled'] === true);
    }

    /**
     * Validate each chosen current size and the environments that include a custom domain.
     *
     * @param  Request  $request  Plan form input.
     * @return array{environments: array<string, string>, included_domains: array<int, string>, worker_pool_id?: int|null, provider_size_id?: int|null}
     */
    public static function validate(Request $request): array
    {
        if ($request->has('provider_size_id')) {
            self::requireProviderSizesSchema();
        }
        $data = $request->validate([
            'provider_size_id' => ['sometimes', 'nullable', 'integer', Rule::exists('provider_sizes', 'id')],
            'worker_pool_id' => ['sometimes', 'nullable', 'integer', Rule::exists('worker_pools', 'id')],
            'environments' => ['required', 'array:development,staging,production'],
            'environments.*' => ['nullable', 'string', 'max:64'],
            'domain_enabled' => ['sometimes', 'array:development,staging,production'],
            'domain_enabled.*' => ['required', 'boolean'],
            'domain_prices' => ['prohibited'],
        ]);
        $environments = array_filter($data['environments'], fn ($id) => filled($id));
        if ($environments === []) {
            throw ValidationException::withMessages(['environments' => Copy::text('messages.plans.environment-required')]);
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

        $terms = ['environments' => $environments, 'included_domains' => $includedDomains];
        if (array_key_exists('provider_size_id', $data)) {
            $terms['provider_size_id'] = $data['provider_size_id'] === null ? null : (int) $data['provider_size_id'];
        }
        if (array_key_exists('worker_pool_id', $data)) {
            if ($data['worker_pool_id'] !== null) {
                $pool = WorkerPool::findOrFail($data['worker_pool_id']);
                $existing = $request->route('plan');
                $unchanged = is_numeric($existing)
                    && PortalPlan::whereKey((int) $existing)->where('worker_pool_id', $pool->id)->exists();
                if ((! $pool->enabled || ! app(WorkerPools::class)->enabled()) && ! $unchanged) {
                    throw ValidationException::withMessages(['worker_pool_id' => Copy::text('messages.worker-pools.disabled')]);
                }
            }
            $terms['worker_pool_id'] = $data['worker_pool_id'] === null ? null : (int) $data['worker_pool_id'];
        }

        return $terms;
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
        $parts = [];
        foreach ($terms['environments'] ?? [] as $environment => $id) {
            try {
                $name = EnvironmentSizes::find($environment, $id)['name'];
            } catch (Throwable) {
                $name = (string) $id;
            }
            $parts[] = ucfirst($environment).': '.$name
                .(in_array($environment, $terms['included_domains'] ?? [], true) ? ' with custom domain' : '');
        }

        return mb_substr(implode(', ', $parts), 0, 500);
    }

    /**
     * List each included environment and its size for the plan table.
     *
     * @param  PortalPlan  $plan  Plan record.
     * @return array<int, string>
     */
    public static function summary(PortalPlan $plan): array
    {
        $lines = [];
        if ($plan->worker_pool_id !== null) {
            $lines[] = $plan->workerPool->modeLabel().' — '.$plan->workerPool->name;
        }
        foreach ($plan->environments ?? [] as $environment => $size) {
            $lines[] = ucfirst($environment).': '.$size;
        }

        return $lines;
    }
}
