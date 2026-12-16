<?php

namespace MM\Aeris\Features;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Organizations\Models\Organization;
use RuntimeException;

class Features
{
    /** @var array<string, Feature> */
    private array $features = [];

    /** @var array<string, array<int, array{callback: Closure, priority: int, feature: ?string}>> */
    private array $filters = [];

    /**
     * Register an immutable definition, rejecting duplicate or malformed identifiers.
     *
     * @param  Feature  $feature  Package definition.
     * @return void
     */
    public function register(Feature $feature): void
    {
        $this->assertIdentifier($feature->id);
        if (isset($this->features[$feature->id])) {
            throw new InvalidArgumentException('Duplicate Aeris feature: '.$feature->id);
        }
        foreach (['pages' => Page::class, 'cards' => Card::class, 'forms' => Form::class, 'settings' => Setting::class, 'integrations' => Integration::class, 'guides' => Guide::class, 'mailers' => MailSender::class, 'backupStorage' => BackupStorage::class, 'serviceTypes' => ServiceType::class] as $group => $class) {
            $ids = [];
            foreach ($feature->{$group} as $item) {
                if (! $item instanceof $class) {
                    throw new InvalidArgumentException('Invalid Aeris feature '.$group.': '.$feature->id);
                }
                $id = $item instanceof Setting ? $item->key : ($item instanceof Integration ? $item->provider : $item->id);
                $this->assertIdentifier($id);
                if (($item instanceof MailSender && $id === 'default') || ($item instanceof BackupStorage && $id === 'aeris')) {
                    throw new InvalidArgumentException('Reserved Aeris mail sender identifier: '.$id);
                }
                if (isset($ids[$id])) {
                    throw new InvalidArgumentException('Duplicate Aeris '.$group.' identifier: '.$id);
                }
                $ids[$id] = true;
                if ($item instanceof Page && (! in_array($item->section, ['settings', 'workspace', 'services', 'organization'], true)
                    || ($item->route === null && $item->view === '')
                    || ($item->scope === Scope::Organization && $item->section !== 'organization')
                    || ($item->scope === Scope::Operator && $item->section === 'organization'))) {
                    throw new InvalidArgumentException('Invalid Aeris page: '.$id);
                }
                if ($item instanceof Setting) {
                    $this->assertSetting($item);
                }
                if ($item instanceof ServiceType) {
                    $this->assertServiceType($item);
                }
                if (($item instanceof Card || $item instanceof Integration || $item instanceof Guide) && $item->view === '') {
                    throw new InvalidArgumentException('An Aeris contribution must declare its view: '.$id);
                }
            }
        }
        foreach ($feature->dependencies as $dependency) {
            if (! is_string($dependency)) {
                throw new InvalidArgumentException('Aeris feature dependencies must be identifiers.');
            }
            $this->assertIdentifier($dependency);
        }
        foreach ($this->features as $existing) {
            foreach (['forms' => 'id', 'integrations' => 'provider', 'guides' => 'id', 'mailers' => 'id', 'backupStorage' => 'id', 'serviceTypes' => 'id'] as $group => $key) {
                if (array_intersect(array_column($feature->{$group}, $key), array_column($existing->{$group}, $key))) {
                    throw new InvalidArgumentException('Duplicate Aeris '.$group.' across features.');
                }
            }
        }
        $this->features[$feature->id] = $feature;
    }

    /**
     * Read all definitions, including disabled features' configuration.
     *
     * @return array<string, Feature>
     */
    public function all(): array
    {
        return $this->features;
    }

    /**
     * Resolve a registered definition without inventing a fallback.
     *
     * @param  string  $id  Feature identifier.
     * @return Feature
     */
    public function get(string $id): Feature
    {
        return $this->features[$id] ?? throw new InvalidArgumentException('Unknown Aeris feature: '.$id);
    }

    /**
     * Resolve feature gates and dependencies, detecting cycles.
     *
     * @param  string  $id  Feature identifier.
     * @param  array<int, string>  $ancestors  Dependency path.
     * @return bool
     */
    public function enabled(string $id, array $ancestors = []): bool
    {
        if (in_array($id, $ancestors, true)) {
            throw new RuntimeException('Cyclic Aeris feature dependency: '.implode(' -> ', [...$ancestors, $id]));
        }
        $feature = $this->get($id);
        foreach ($feature->dependencies as $dependency) {
            if (! $this->enabled($dependency, [...$ancestors, $id])) {
                return false;
            }
        }

        return $feature->enabled === null || $this->boolean(($feature->enabled)(), 'feature '.$id);
    }

    /**
     * Add an ordered filter, optionally tied to an enabled feature.
     *
     * @param  string  $hook  Filter name.
     * @param  Closure  $callback  Receives and returns the filtered value.
     * @param  int  $priority  Lower priorities execute first; ties retain registration order.
     * @param  string|null  $feature  Owning feature.
     * @return void
     */
    public function addFilter(string $hook, Closure $callback, int $priority = 10, ?string $feature = null): void
    {
        $this->assertIdentifier($hook);
        if ($feature !== null) {
            $this->get($feature);
        }
        $this->filters[$hook][] = compact('callback', 'priority', 'feature');
    }

    /**
     * Remove a specific callback at its registered priority.
     *
     * @param  string  $hook  Filter name.
     * @param  Closure  $callback  Registered callback.
     * @param  int  $priority  Registered priority.
     * @return void
     */
    public function removeFilter(string $hook, Closure $callback, int $priority = 10): void
    {
        $this->filters[$hook] = array_values(array_filter($this->filters[$hook] ?? [],
            fn (array $filter): bool => $filter['callback'] !== $callback || $filter['priority'] !== $priority));
    }

    /**
     * Apply filters without swallowing package errors or accepting disabled contributions.
     *
     * @param  string  $hook  Filter name.
     * @param  mixed  $value  Initial value.
     * @param  mixed  ...$context  Explicit context passed to callbacks.
     * @return mixed
     */
    public function applyFilters(string $hook, mixed $value, #[\SensitiveParameter] mixed ...$context): mixed
    {
        $filters = $this->filters[$hook] ?? [];
        usort($filters, fn (array $left, array $right): int => $left['priority'] <=> $right['priority']);
        foreach ($filters as $filter) {
            if ($filter['feature'] === null || $this->enabled($filter['feature'])) {
                $value = ($filter['callback'])($value, ...$context);
            }
        }

        return $value;
    }

    /**
     * Resolve a form and enforce its filtered output shape.
     *
     * @param  string  $id  Form identifier.
     * @param  Request  $request  Authorized rendering or validation request.
     * @return Form
     */
    public function form(string $id, Request $request): Form
    {
        foreach ($this->features as $feature) {
            foreach ($feature->forms as $form) {
                if ($form->id === $id && $this->enabled($feature->id)) {
                    $form = $this->applyFilters('forms.'.$id, $form, $request);
                    if (! $form instanceof Form || $form->id !== $id) {
                        throw new InvalidArgumentException('An Aeris form filter must retain its form identifier and type.');
                    }

                    return $form;
                }
            }
        }
        throw new InvalidArgumentException('Unknown or disabled Aeris form: '.$id);
    }

    /**
     * Build authorized navigation without resolving unauthorized view data.
     *
     * @param  string  $section  Navigation placement.
     * @param  Request  $request  Current request.
     * @param  Organization|null  $organization  Explicit ownership context.
     * @return array<int, array<string, mixed>>
     */
    public function navigation(string $section, Request $request, ?Organization $organization = null): array
    {
        $links = [];
        foreach ($this->features as $feature) {
            if (! $this->enabled($feature->id)) {
                continue;
            }
            foreach ($feature->pages as $page) {
                if ($page->section !== $section || ! $this->visible($page, $request, $organization)) {
                    continue;
                }
                $parameters = $organization === null ? [] : ['organization' => $organization];
                $route = $page->route ?? ($page->scope === Scope::Operator ? 'extensions.show' : 'organizations.extensions.show');
                if ($page->route === null) {
                    $parameters += ['feature' => $feature->id, 'page' => $page->id];
                }
                $links[] = ['href' => route($route, $parameters), 'label' => $page->title, 'id' => $page->id,
                    'native' => $page->route !== null,
                    'current' => $page->route !== null ? $request->routeIs($route, $section === 'settings' ? $route.'.*' : preg_replace('/\.[^.]+\z/', '.*', $route))
                        : $request->routeIs($route) && $request->route('feature') === $feature->id && $request->route('page') === $page->id,
                    'icon' => $page->icon, 'navigate' => true];
            }
        }

        return $links;
    }

    /**
     * Resolve authorized cards in a named slot.
     *
     * @param  string  $slot  Placement identifier.
     * @param  Request  $request  Current request.
     * @param  Organization|null  $organization  Explicit ownership context.
     * @return array<int, array{card: Card, data: array<string, mixed>}>
     */
    public function cards(string $slot, Request $request, ?Organization $organization = null): array
    {
        $cards = [];
        foreach ($this->features as $feature) {
            if (! $this->enabled($feature->id)) {
                continue;
            }
            foreach ($feature->cards as $card) {
                if ($card->slot === $slot && $this->visible($card, $request, $organization)) {
                    $data = $card->data === null ? [] : ($card->data)($request, $organization);
                    if (! is_array($data)) {
                        throw new InvalidArgumentException('Aeris card data must be an array.');
                    }
                    $cards[] = ['card' => $card, 'data' => $data];
                }
            }
        }

        return $cards;
    }

    /**
     * List integrations belonging to enabled features.
     *
     * @return array<string, Integration>
     */
    public function integrations(): array
    {
        $providers = [];
        foreach ($this->features as $feature) {
            if ($this->enabled($feature->id)) {
                foreach ($feature->integrations as $integration) {
                    $providers[$integration->provider] = $integration;
                }
            }
        }

        return $providers;
    }

    /**
     * List mail senders belonging to enabled features.
     *
     * @return array<string, MailSender>
     */
    public function mailers(): array
    {
        $senders = [];
        foreach ($this->features as $feature) {
            if ($this->enabled($feature->id)) {
                foreach ($feature->mailers as $sender) {
                    $senders[$sender->id] = $sender;
                }
            }
        }

        return $senders;
    }

    /**
     * List purchasable service types belonging to enabled features, in registration order.
     *
     * @return array<string, ServiceType>
     */
    public function serviceTypes(): array
    {
        $types = [];
        foreach ($this->features as $feature) {
            if ($this->enabled($feature->id)) {
                foreach ($feature->serviceTypes as $type) {
                    if ($type->enabled === null || $this->boolean(($type->enabled)(), 'service type '.$type->id)) {
                        $types[$type->id] = $type;
                    }
                }
            }
        }

        return $types;
    }

    /**
     * Resolve a service type even when its feature is disabled, so existing plans stay readable.
     *
     * @param  string  $id  Service type identifier.
     * @return ServiceType|null
     */
    public function serviceType(string $id): ?ServiceType
    {
        foreach ($this->features as $feature) {
            foreach ($feature->serviceTypes as $type) {
                if ($type->id === $id) {
                    return $type;
                }
            }
        }

        return null;
    }

    /**
     * List every backup storage provider, including disabled features' providers that still hold backups.
     *
     * @return array<string, array{storage: BackupStorage, enabled: bool}>
     */
    public function backupStorage(): array
    {
        $providers = [];
        foreach ($this->features as $feature) {
            foreach ($feature->backupStorage as $storage) {
                $providers[$storage->id] = ['storage' => $storage, 'enabled' => $this->enabled($feature->id)];
            }
        }

        return $providers;
    }

    /**
     * Resolve a provider even when its feature is disabled and retains resources.
     *
     * @param  string  $provider  Provider identifier.
     * @return Integration
     */
    public function integration(string $provider): Integration
    {
        foreach ($this->features as $feature) {
            foreach ($feature->integrations as $integration) {
                if ($integration->provider === $provider) {
                    return $integration;
                }
            }
        }
        throw new InvalidArgumentException('Unknown Aeris integration provider: '.$provider);
    }

    /**
     * Find registered help without exposing a separate unauthenticated endpoint.
     *
     * @param  string  $id  Globally namespaced guide identifier.
     * @return array{feature: Feature, guide: Guide}|null
     */
    public function guide(string $id): ?array
    {
        foreach ($this->features as $feature) {
            foreach ($feature->guides as $guide) {
                if ($guide->id === $id) {
                    return ['feature' => $feature, 'guide' => $guide];
                }
            }
        }

        return null;
    }

    /**
     * Authorize a contribution within the existing operator authentication realm.
     *
     * @param  Page|Card  $item  Contribution.
     * @param  Request  $request  Current request.
     * @param  Organization|null  $organization  Target organization.
     * @return bool
     */
    public function visible(Page|Card $item, Request $request, ?Organization $organization = null): bool
    {
        if (! $this->allowed($item->scope, $request, $organization)) {
            return false;
        }

        return $item->visible === null || $this->boolean(($item->visible)($request, $organization), 'visibility');
    }

    /**
     * Check the authentication and ownership boundary independently of presentation.
     *
     * @param  Scope  $scope  Required scope.
     * @param  Request  $request  Current request.
     * @param  Organization|null  $organization  Explicit organization context.
     * @return bool
     */
    public function allowed(Scope $scope, Request $request, ?Organization $organization = null): bool
    {
        $user = $request->user('web');
        if ($user === null || ($scope === Scope::Operator && $organization !== null)
            || ($scope === Scope::Organization && $organization === null)) {
            return false;
        }
        if ($user->role !== PortalRole::SuperAdmin && ($scope !== Scope::Organization
            || $user->role !== PortalRole::OrganizationManager
            || ! $user->organizationAssignments()->where('organization_id', $organization->id)->exists())) {
            return false;
        }

        return true;
    }

    /**
     * Require actual booleans from authorization and readiness callbacks.
     *
     * @param  mixed  $value  Callback result.
     * @param  string  $context  Error context.
     * @return bool
     */
    private function boolean(mixed $value, string $context): bool
    {
        if (! is_bool($value)) {
            throw new InvalidArgumentException('Aeris '.$context.' callback must return a boolean.');
        }

        return $value;
    }

    /**
     * Reject settings Aeris cannot render, validate or store.
     *
     * @param  Setting  $setting  Declared setting.
     * @return void
     */
    private function assertSetting(Setting $setting): void
    {
        if (! preg_match('/\A[a-z][a-z0-9_]*\z/', $setting->key)
            || ! in_array($setting->type, ['text', 'email', 'number', 'date', 'textarea', 'checkbox', 'select'], true)
            || ($setting->secret && $setting->type !== 'text')
            || ($setting->type === 'select' && ($setting->options === [] || collect($setting->options)->contains(
                fn ($label, $value) => ! is_string($value) || ! is_string($label))))
            || ($setting->type !== 'select' && $setting->options !== [])) {
            throw new InvalidArgumentException('Invalid Aeris setting: '.$setting->key);
        }
    }

    /**
     * Reject service types without a plan form, a usable prefix or valid operator-only settings.
     *
     * @param  ServiceType  $type  Declared service type.
     * @return void
     */
    private function assertServiceType(ServiceType $type): void
    {
        if ($type->planForm === '' || trim($type->prefix) === '' || str_contains($type->prefix, ':') || strlen($type->id) > 100
            || ($type->provisionRoute !== null && ! preg_match('/\A[a-z][a-z0-9_.-]*\z/', $type->provisionRoute))) {
            throw new InvalidArgumentException('Invalid Aeris service type: '.$type->id);
        }
        $keys = [];
        foreach ($type->settings as $setting) {
            if (! $setting instanceof Setting || $setting->scope !== Scope::Operator || isset($keys[$setting->key])) {
                throw new InvalidArgumentException('Invalid Aeris service type setting: '.$type->id);
            }
            $this->assertSetting($setting);
            $keys[$setting->key] = true;
        }
    }

    /**
     * Validate identifiers used in registries, filter names and route parameters.
     *
     * @param  string  $id  Identifier.
     * @return void
     */
    private function assertIdentifier(string $id): void
    {
        if (! preg_match('/\A[a-z][a-z0-9_.-]{0,119}\z/', $id)) {
            throw new InvalidArgumentException('Invalid Aeris identifier: '.$id);
        }
    }
}
