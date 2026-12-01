# Aeris Foundations

The reusable Laravel package behind Aeris, namespaced `MM\Aeris`. Requires
PHP 8.3+ and Laravel 13. Install through `mirror-and-mountain/aeris` for a ready
application, or add this package to an existing Laravel application.

## Installation

```sh
composer require mirror-and-mountain/aeris-foundations:^1.0
php artisan vendor:publish --tag=aeris-config
php artisan vendor:publish --tag=aeris-assets
php artisan migrate
php artisan aeris:portal-user
```

These commands require a published release; the initial extraction is not yet
available on Packagist. For local development, use a Composer path repository
pointing at this directory and assign its development version `1.0.0`.

The service provider is auto-discovered. It registers namespaced views,
authenticated routes, Livewire components, console commands and the hourly
managed-SSH-key rotation schedule. Run Laravel's queue worker and scheduler.
The host must configure a persistent application key and writable storage.

The package owns the `users`, `portal_users`, `sessions` and related Aeris
tables. Remove conflicting default create-users/session migrations from a new
host **before migrating**. Keep the host's queue/cache migrations. This is a
fresh v1 schema, not an upgrade path for the former portal.

Both account types share one database but have separate `web` and `management`
guards. Existing hosts must reserve these guards and the package's route paths.
Do not install over an unrelated application's user schema without adapting it.

Publishable tags: `aeris-config`, `aeris-views`, `aeris-assets`. Republish assets
when upgrading. Browser dependencies are bundled and shipped in `public/`;
operators do not need Node. Maintainers run `npm ci && npm run build` before
releasing and commit the generated editor bundle and its license notices.

## Application configuration

Set `AERIS_NAME` (default **Aeris**) and `APP_URL` in the host `.env`. Saved
branding in portal settings overrides the initial name. See `config/aeris.php`
and the starter's `.env.example` for feature flags.

Hosted access requires a canonical HTTPS origin, `APP_DEBUG=false`, secure
HTTP-only cookies and explicitly trusted reverse proxies where applicable.
The starter provides this bootstrap. For another host, replace Laravel's
global `Illuminate\Http\Middleware\TrustProxies` with
`MM\Aeris\Http\Middleware\TrustPortalProxies`; never configure wildcard trust.
The same middleware must apply to the Livewire update endpoint.

## Extending account and organization forms

Add your own application migration with the extra columns, then publish
`config/aeris.php` and declare fields under `forms.portal_user`, `forms.user`
or `forms.organization`:

```php
'forms' => [
    'portal_user' => [],
    'user' => [
        'telephone' => [
            'label' => 'Telephone',
            'type' => 'text',
            'rules' => ['nullable', 'string', 'max:40'],
            'help' => 'Optional contact number.',
        ],
    ],
    'organization' => [
        'billing_reference' => [
            'label' => 'Billing reference',
            'type' => 'text',
            'rules' => ['required', 'string', 'max:80'],
            'realms' => ['portal'],
        ],
    ],
],
```

Fields render and validate on supported create/edit forms, including account
profiles, invitations, administrative user creation, organization-owner forms
and Livewire organization creation. Portal-user creation also prompts for these
fields in `aeris:portal-user`. Only configured, validated fields are persisted,
in the same transaction as core changes; custom fields need not be mass
assignable. Existing authorization and password-confirmation rules still apply.

Options:

- `type`: `text` (default), `email`, `number`, `date`, `textarea`, `select`, `checkbox`.
- `options`: value-to-label mapping for selects.
- `default`, `help`: initial value and descriptive text.
- `operations`: `['create', 'update']` by default; limit to either operation.
- `realms`: `['portal', 'user']` by default. Restrict administrative-only fields
  to `['portal']`; hidden fields are also excluded from validation/persistence.
- `create_rules` / `update_rules`: override `rules` for an operation.
- `view`: optional Blade partial receiving `field`, `name`, `value` and `id`.
  Livewire custom controls must bind to `extensionFields.<name>`.

Use scalar arrays and Laravel rule strings or rule class names so configuration
can be cached. Do not put closures into configuration. Core fields such as roles,
MFA, verification, ownership IDs and limits cannot be registered as extensions.
Unknown submitted fields are ignored. Defaults are display defaults; database
defaults/nullability must cover account creation outside these forms (for example
OAuth/onboarding), and fields restricted to a different realm.

For custom behavior/casts, extend the package models and configure:

```php
'models' => [
    'portal_user' => App\Models\PortalUser::class,
    'user' => App\Models\User::class,
    'organization' => App\Models\Organization::class,
],
```

Each class must extend its matching `MM\Aeris\Models` base class. Table names,
relationships, authentication, user factories and implicit organization route
binding retain the configured subclasses. Do not change their table/key names
or database connection: Aeris uses one database.

## Development

```sh
composer install
npm ci
npm run build
vendor/bin/phpunit
vendor/bin/pint --test
```

Tests boot a clean Laravel application through Orchestra Testbench and use one
ephemeral SQLite database. Production starter smoke tests should also exercise
MariaDB and both Compose flag variants before release.
