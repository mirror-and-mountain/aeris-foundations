<?php

use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\User;

$profile = env('AERIS_FEATURE_PROFILE', 'local');
if (! in_array($profile, ['local', 'hosting'], true)) {
    throw new InvalidArgumentException('AERIS_FEATURE_PROFILE must be local or hosting.');
}
$hostingFeatures = $profile === 'hosting';

return [
    'name' => env('AERIS_NAME', env('APP_NAME', 'Aeris')),
    'models' => [
        'portal_user' => PortalUser::class,
        'user' => User::class,
        'organization' => Organization::class,
    ],
    'forms' => [
        'portal_user' => [],
        'user' => [],
        'organization' => [],
    ],
    'access_mode' => env('AERIS_ACCESS_MODE', 'local'),
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', env('AERIS_TRUSTED_PROXIES', ''))))),
    'management_require_mfa' => env('AERIS_MANAGEMENT_REQUIRE_MFA', true),
    'feature_profile' => $profile,
    'organizations_enabled' => env('AERIS_ORGANIZATIONS_ENABLED', $hostingFeatures),
    'users_enabled' => env('AERIS_USERS_ENABLED', $hostingFeatures),
    'local_site_creation_enabled' => env('AERIS_LOCAL_SITE_CREATION_ENABLED', true),
    'user_organization_creation_enabled' => env('AERIS_USER_ORGANIZATION_CREATION_ENABLED', true),
    'user_site_provisioning_enabled' => env('AERIS_USER_SITE_PROVISIONING_ENABLED', true),
    'onboarding_api_enabled' => env('AERIS_ONBOARDING_API_ENABLED', false),
    'onboarding_api_token' => env('AERIS_ONBOARDING_API_TOKEN'),
    'cloudflare_provisioning_enabled' => env('CLOUDFLARE_PROVISIONING_ENABLED', false),
    'social_login_enabled' => env('AERIS_SOCIAL_LOGIN_ENABLED', false),
    'social_providers' => [
        'google' => env('AERIS_SOCIAL_GOOGLE_ENABLED', false),
        'microsoft' => env('AERIS_SOCIAL_MICROSOFT_ENABLED', false),
        'github' => env('AERIS_SOCIAL_GITHUB_ENABLED', false),
    ],
    'base_domain' => env('AERIS_BASE_DOMAIN'),
];
