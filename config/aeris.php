<?php

use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Users\Models\User;

/*
|--------------------------------------------------------------------------
| Feature Profile
|--------------------------------------------------------------------------
|
| The "local" profile disables organizations by default; the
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
    | Stylesheet
    |--------------------------------------------------------------------------
    |
    | URL or asset path of the stylesheet the portal layouts load. Leave null
    | to use the compiled stylesheet published with the aeris-assets tag. Point
    | it at your own build to customise the theme tokens and components.
    |
    */

    'stylesheet' => env('AERIS_STYLESHEET'),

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
        'user' => User::class,
        'organization' => Organization::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Form Extensions
    |--------------------------------------------------------------------------
    |
    | Define additional fields for users and organizations.
    | Fields must have corresponding model/database attributes; see the
    | package documentation for supported field options and validation.
    |
    */

    'forms' => [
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
    | Confirmed provisioning environments are checked every 15 seconds instead.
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
    'webhook_queue_connection' => env('AERIS_WEBHOOK_QUEUE_CONNECTION', env('QUEUE_CONNECTION', 'database')),
    'webhook_queue' => env('AERIS_WEBHOOK_QUEUE'),
    'webhook_local_origins' => array_values(array_filter(array_map('trim', explode(',', env('AERIS_WEBHOOK_LOCAL_ORIGINS', ''))))),

    /*
    | Email alerts use the configured Laravel mailer, including the log driver.
    | Run the scheduler and a durable consumer; retry_after must exceed 60 seconds.
    */
    'alert_queue_connection' => env('AERIS_ALERT_QUEUE_CONNECTION', env('QUEUE_CONNECTION', 'database')),
    'alert_queue' => env('AERIS_ALERT_QUEUE'),

    /*
    |--------------------------------------------------------------------------
    | Portal Features and Local Sites
    |--------------------------------------------------------------------------
    |
    | organizations_enabled: Default availability of organizations.
    | local_site_creation_enabled: Default permission to create local sites.
    | These defaults can be overridden in saved portal settings.
    |
    | local_default_worker: Name of the preselected worker for local sites.
    | allow_local_site_links: Show worker-local HTTP links when browsers
    | can access the worker's local addresses.
    |
    */

    'organizations_enabled' => env('AERIS_ORGANIZATIONS_ENABLED', $hostingFeatures),
    'local_site_creation_enabled' => env('AERIS_LOCAL_SITE_CREATION_ENABLED', true),
    'local_default_worker' => env('AERIS_LOCAL_DEFAULT_WORKER'),
    'allow_local_site_links' => env('AERIS_ALLOW_LOCAL_SITE_LINKS', false),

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

];
