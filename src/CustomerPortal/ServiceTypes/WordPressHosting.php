<?php

namespace MM\Aeris\CustomerPortal\ServiceTypes;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\FeatureSettings;
use MM\Aeris\Features\ServiceType;
use MM\Aeris\Features\Setting;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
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
            fn (): array => ['sizes' => EnvironmentSizes::current(), 'environments' => ResourcePlans::ENVIRONMENTS],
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
     * @return array{environments: array<string, string>, included_domains: array<int, string>}
     */
    public static function validate(Request $request): array
    {
        $data = $request->validate([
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

        return ['environments' => $environments, 'included_domains' => $includedDomains];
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
        foreach ($plan->environments ?? [] as $environment => $size) {
            $lines[] = ucfirst($environment).': '.$size;
        }

        return $lines;
    }
}
