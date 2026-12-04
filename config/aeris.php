<?php

use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\User;

/*
|--------------------------------------------------------------------------
| Feature Profile
|--------------------------------------------------------------------------
|
| The "local" profile disables organizations and users by default; the
| "hosting" profile enables them. Explicit environment settings take
| precedence, and saved portal settings can override those defaults.
|
*/

$profile = env('AERIS_FEATURE_PROFILE', 'local');
if (! in_array($profile, ['local', 'hosting'], true)) {
    throw new InvalidArgumentException('AERIS_FEATURE_PROFILE must be local or hosting.');
}
$hostingFeatures = $profile === 'hosting';

return [

    /*
    |--------------------------------------------------------------------------
    | Portal Name
    |--------------------------------------------------------------------------
    |
    | The initial portal name defaults to APP_NAME. A name saved in portal
    | settings takes precedence over this value.
    |
    */

    'name' => env('AERIS_NAME', env('APP_NAME', 'Aeris')),

    /*
    |--------------------------------------------------------------------------
    | Model Extensions
    |--------------------------------------------------------------------------
    |
    | Replace these classes with subclasses of the corresponding Aeris
    | models to add application-specific attributes or behavior.
    |
    */

    'models' => [
        'portal_user' => PortalUser::class,
        'user' => User::class,
        'organization' => Organization::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Form Extensions
    |--------------------------------------------------------------------------
    |
    | Define additional fields for portal users, users, and organizations.
    | Fields must have corresponding model/database attributes; see the
    | package documentation for supported field options and validation.
    |
    */

    'forms' => [
        'portal_user' => [],
        'user' => [],
        'organization' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Portal Access
    |--------------------------------------------------------------------------
    |
    | access_mode: "local" restricts access to localhost and requires
    | AERIS_LOCAL_PORTAL_ENABLED=true; "hosted" enforces the HTTPS APP_URL.
    | trusted_proxies: Explicit proxy IPs or scoped CIDRs whose forwarded
    | headers are trusted. Leave empty when connecting directly.
    | management_require_mfa: Require portal management users to enroll in
    | two-factor authentication before accessing management features.
    |
    */

    'access_mode' => env('AERIS_ACCESS_MODE', 'local'),
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', env('AERIS_TRUSTED_PROXIES', ''))))),
    'management_require_mfa' => env('AERIS_MANAGEMENT_REQUIRE_MFA', true),

    /*
    |--------------------------------------------------------------------------
    | Worker Bundle Queue
    |--------------------------------------------------------------------------
    |
    | Select the durable Laravel queue connection used to build worker
    | bundles on the "worker-bundles" queue. For database or Redis, its
    | retry_after must exceed the 900-second bundle job timeout.
    |
    */

    'worker_bundle_queue_connection' => env('AERIS_WORKER_BUNDLE_QUEUE_CONNECTION', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Site Backup Storage
    |--------------------------------------------------------------------------
    |
    | Named Laravel filesystem disk for new private site backup archives.
    | Existing backups continue to use their originally recorded disk.
    |
    */

    'backup_disk' => env('AERIS_BACKUP_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Worker and Environment Monitoring
    |--------------------------------------------------------------------------
    |
    | worker_status_enabled: Enable scheduled worker and environment checks.
    | worker_status_queue_connection: Database or Redis queue connection.
    | worker_status_queue: Queue name; defaults to the connection's queue.
    | worker_status_interval: Check interval in seconds, bounded to 30-300.
    | worker_status_batch_size: Maximum checks dispatched per batch, 1-100.
    | worker_status_max_pending: Queue/lease capacity per monitor, 1-200.
    |
    | The monitoring connection's retry_after must exceed 20 seconds. Run
    | the scheduler and a queue worker for checks to be dispatched and run.
    |
    */

    'worker_status_enabled' => env('AERIS_WORKER_STATUS_ENABLED', true),
    'worker_status_queue_connection' => env('AERIS_WORKER_STATUS_QUEUE_CONNECTION', env('QUEUE_CONNECTION', 'database')),
    'worker_status_queue' => env('AERIS_WORKER_STATUS_QUEUE'),
    'worker_status_interval' => env('AERIS_WORKER_STATUS_INTERVAL', 60),
    'worker_status_batch_size' => env('AERIS_WORKER_STATUS_BATCH_SIZE', 10),
    'worker_status_max_pending' => env('AERIS_WORKER_STATUS_MAX_PENDING', 20),

    /*
    |--------------------------------------------------------------------------
    | Portal Features and Local Sites
    |--------------------------------------------------------------------------
    |
    | organizations_enabled: Default availability of organizations.
    | users_enabled: Default availability of user accounts; organizations
    | must also be enabled. Both defaults depend on the feature profile.
    | local_site_creation_enabled: Default permission to create local sites.
    | These three defaults can be overridden in saved portal settings.
    |
    | local_default_worker: Name of the preselected worker for local sites.
    | allow_local_site_links: Show worker-local HTTP links when browsers
    | can access the worker's local addresses.
    |
    */

    'organizations_enabled' => env('AERIS_ORGANIZATIONS_ENABLED', $hostingFeatures),
    'users_enabled' => env('AERIS_USERS_ENABLED', $hostingFeatures),
    'local_site_creation_enabled' => env('AERIS_LOCAL_SITE_CREATION_ENABLED', true),
    'local_default_worker' => env('AERIS_LOCAL_DEFAULT_WORKER'),
    'allow_local_site_links' => env('AERIS_ALLOW_LOCAL_SITE_LINKS', false),

    /*
    |--------------------------------------------------------------------------
    | User Self-Service
    |--------------------------------------------------------------------------
    |
    | user_organization_creation_enabled: Allow user registration and
    | organization creation through the user portal.
    | user_site_provisioning_enabled: Allow authorized organization users to
    | provision and manage their site environments.
    |
    */

    'user_organization_creation_enabled' => env('AERIS_USER_ORGANIZATION_CREATION_ENABLED', true),
    'user_site_provisioning_enabled' => env('AERIS_USER_SITE_PROVISIONING_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Onboarding API
    |--------------------------------------------------------------------------
    |
    | onboarding_api_enabled: Enable the optional local-mode onboarding API
    | when user accounts are enabled.
    | onboarding_api_token: Its bearer token; use at least 32 characters
    | without whitespace and keep it private.
    |
    */

    'onboarding_api_enabled' => env('AERIS_ONBOARDING_API_ENABLED', false),
    'onboarding_api_token' => env('AERIS_ONBOARDING_API_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Cloudflare Provisioning
    |--------------------------------------------------------------------------
    |
    | Allow Cloudflare write operations for environment-configured
    | integrations. A saved integration's enabled state takes precedence.
    |
    */

    'cloudflare_provisioning_enabled' => env('CLOUDFLARE_PROVISIONING_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Social Login
    |--------------------------------------------------------------------------
    |
    | social_login_enabled: Enable social sign-in for user accounts.
    | social_providers: Enable Google, Microsoft, or GitHub individually.
    | Configure each enabled provider's credentials in services.php.
    |
    */

    'social_login_enabled' => env('AERIS_SOCIAL_LOGIN_ENABLED', false),
    'social_providers' => [
        'google' => env('AERIS_SOCIAL_GOOGLE_ENABLED', false),
        'microsoft' => env('AERIS_SOCIAL_MICROSOFT_ENABLED', false),
        'github' => env('AERIS_SOCIAL_GITHUB_ENABLED', false),
    ],
];
