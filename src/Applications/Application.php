<?php

namespace MM\Aeris\Applications;

use MM\Aeris\Applications\Contracts\HostedApplication;
use MM\Aeris\Support\Copy;

/**
 * Shared defaults that read display text from the `applications.<id>` page copy.
 */
abstract class Application implements HostedApplication
{
    /**
     * Short display name from page copy.
     *
     * @return string
     */
    public function label(): string
    {
        return Copy::text('pages.applications.'.$this->id().'.label');
    }

    /**
     * Hosting product name from page copy.
     *
     * @return string
     */
    public function hostingLabel(): string
    {
        return Copy::text('pages.applications.'.$this->id().'.hosting');
    }

    /**
     * Description from page copy.
     *
     * @return string
     */
    public function description(): string
    {
        return Copy::text('pages.applications.'.$this->id().'.description');
    }

    /**
     * Native SSH opens at the project root by default.
     *
     * @return string
     */
    public function sshWorkspacePath(): string
    {
        return '/var/www/html';
    }

    /**
     * The editor opens the whole project by default.
     *
     * @param  string  $themeSlug  The site's theme slug.
     * @return string
     */
    public function editorWorkspacePath(string $themeSlug): string
    {
        return '/var/www/html';
    }

    /**
     * No optional capabilities by default.
     *
     * @return array<int, string>
     */
    public function capabilities(): array
    {
        return [];
    }
}
