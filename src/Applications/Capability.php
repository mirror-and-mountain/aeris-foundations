<?php

namespace MM\Aeris\Applications;

/**
 * Optional operations a hosted application can support; IDs match the worker's internal/apps capabilities.
 */
final class Capability
{
    /** WP-CLI operations such as site information refresh and WordPress URL rewriting. */
    public const WORDPRESS_CLI = 'wordpress-cli';

    /** Creating WordPress administrator accounts. */
    public const WORDPRESS_ADMIN = 'wordpress-admin';

    /** Content synchronization between environments. */
    public const PORTAL_SYNC = 'portal-sync';

    /** Seeding an environment on another worker from the site's theme. */
    public const THEME_SEED = 'theme-seed';

    /** Rewriting stored URLs when an address changes. */
    public const SEARCH_REPLACE = 'search-replace';
}
