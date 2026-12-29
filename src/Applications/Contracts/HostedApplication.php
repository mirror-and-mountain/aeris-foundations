<?php

namespace MM\Aeris\Applications\Contracts;

/**
 * An application that Web Hosting can run in a site environment, such as Meros or Laravel.
 *
 * The ID is shared with the worker, image names and stored records, so it must never change.
 */
interface HostedApplication
{
    /**
     * Stable identifier used by the worker, images, plans and site records.
     *
     * @return string
     */
    public function id(): string;

    /**
     * Short display name, such as "Meros (WP)".
     *
     * @return string
     */
    public function label(): string;

    /**
     * Display name of the hosting product, such as "Meros (WP) Hosting".
     *
     * @return string
     */
    public function hostingLabel(): string;

    /**
     * Plain-text description for operators and customers.
     *
     * @return string
     */
    public function description(): string;

    /**
     * The workspace path reported by the worker for native SSH.
     *
     * @return string
     */
    public function sshWorkspacePath(): string;

    /**
     * The code folder the worker opens in the development editor.
     *
     * Must match the worker's app definition, which owns the same layout.
     *
     * @param  string  $themeSlug  The site's theme slug, which is its site slug.
     * @return string
     */
    public function editorWorkspacePath(string $themeSlug): string;

    /**
     * Optional behaviour the application supports, such as wordpress-cli or theme-seed.
     *
     * @return array<int, string>
     */
    public function capabilities(): array;
}
