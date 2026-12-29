<?php

namespace MM\Aeris\Applications\Meros;

use MM\Aeris\Applications\Application;
use MM\Aeris\Applications\Capability;

/**
 * WordPress running the Meros theme.
 */
class MerosApplication extends Application
{
    public const ID = 'meros';

    /**
     * Stable Meros identifier.
     *
     * @return string
     */
    public function id(): string
    {
        return self::ID;
    }

    /**
     * Native SSH opens at the WordPress document root.
     *
     * @return string
     */
    public function sshWorkspacePath(): string
    {
        return '/var/www/html/public';
    }

    /**
     * The editor opens the site's Meros theme.
     *
     * @param  string  $themeSlug  The site's theme slug.
     * @return string
     */
    public function editorWorkspacePath(string $themeSlug): string
    {
        return '/var/www/html/public/wp-content/themes/'.$themeSlug;
    }

    /**
     * WordPress-specific operations available to Meros sites.
     *
     * @return array<int, string>
     */
    public function capabilities(): array
    {
        return [Capability::WORDPRESS_CLI, Capability::WORDPRESS_ADMIN, Capability::PORTAL_SYNC, Capability::THEME_SEED, Capability::SEARCH_REPLACE];
    }
}
