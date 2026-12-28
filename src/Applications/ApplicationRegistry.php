<?php

namespace MM\Aeris\Applications;

use InvalidArgumentException;
use MM\Aeris\Applications\Contracts\HostedApplication;

/**
 * The applications this portal can host, registered through `aeris.applications`.
 */
class ApplicationRegistry
{
    /** Identifier rule shared with aeris-worker's app registry. */
    public const ID_PATTERN = '/\A[a-z][a-z0-9-]{0,31}\z/';

    /** Shared template and image roles that application IDs must not shadow. */
    public const RESERVED = ['app', 'apps', 'base', 'database', 'development-tools', 'dns-proxy', 'editor',
        'mariadb', 'release', 'runtime', 'setup', 'shared', 'ssh', 'test-db'];

    /** @var array<string, HostedApplication> */
    private array $applications = [];

    /**
     * Register configured applications in their configured order.
     *
     * @param  array<int, class-string<HostedApplication>|HostedApplication>  $applications  Application classes or instances.
     * @return void
     */
    public function __construct(array $applications)
    {
        foreach ($applications as $application) {
            $application = is_string($application) ? app($application) : $application;
            if (! $application instanceof HostedApplication) {
                throw new InvalidArgumentException('Hosted applications must implement '.HostedApplication::class.'.');
            }
            $id = $application->id();
            if (! self::validId($id) || isset($this->applications[$id])) {
                throw new InvalidArgumentException("Invalid or duplicate hosted application ID [$id].");
            }
            $this->applications[$id] = $application;
        }
    }

    /**
     * Report whether an identifier follows the shared application ID rule.
     *
     * @param  string  $id  Candidate identifier.
     * @return bool
     */
    public static function validId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1 && ! in_array($id, self::RESERVED, true);
    }

    /**
     * List registered applications keyed by ID.
     *
     * @return array<string, HostedApplication>
     */
    public function all(): array
    {
        return $this->applications;
    }

    /**
     * List registered application IDs.
     *
     * @return array<int, string>
     */
    public function ids(): array
    {
        return array_keys($this->applications);
    }

    /**
     * Report whether an application is registered.
     *
     * @param  mixed  $id  Untrusted application ID.
     * @return bool
     */
    public function has(mixed $id): bool
    {
        return is_string($id) && isset($this->applications[$id]);
    }

    /**
     * Find a registered application.
     *
     * @param  string  $id  Application ID.
     * @return HostedApplication
     */
    public function find(string $id): HostedApplication
    {
        return $this->applications[$id] ?? throw new InvalidArgumentException("Unknown hosted application [$id].");
    }

    /**
     * Report whether an application supports an optional capability.
     *
     * @param  string|null  $id  Application ID.
     * @param  string  $capability  Capability name.
     * @return bool
     */
    public function supports(?string $id, string $capability): bool
    {
        return $this->has($id) && in_array($capability, $this->applications[$id]->capabilities(), true);
    }

    /**
     * Report whether new sites of an application start with an administrator account.
     *
     * @param  string|null  $id  Application ID.
     * @return bool
     */
    public function requiresAdministrator(?string $id): bool
    {
        return $this->supports($id, Capability::WORDPRESS_ADMIN);
    }

    /**
     * Validation rules for the initial administrator, prohibiting the fields for applications without one.
     *
     * @param  string|null  $id  Application ID.
     * @return array<string, array<int, string>>
     */
    public function administratorRules(?string $id): array
    {
        if (! $this->requiresAdministrator($id)) {
            return ['admin_user' => ['prohibited'], 'admin_email' => ['prohibited'], 'password' => ['prohibited']];
        }

        return [
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
        ];
    }
}
