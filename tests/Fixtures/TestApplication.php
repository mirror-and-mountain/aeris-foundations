<?php

namespace Tests\Fixtures;

use MM\Aeris\Applications\Application;

/**
 * Hosted application registered only by tests, with configurable capabilities.
 */
class TestApplication extends Application
{
    /**
     * Describe a test application.
     *
     * @param  string  $applicationId  Registered application ID.
     * @param  array<int, string>  $applicationCapabilities  Declared capabilities.
     * @return void
     */
    public function __construct(private string $applicationId, private array $applicationCapabilities = []) {}

    /**
     * Stable test application identifier.
     *
     * @return string
     */
    public function id(): string
    {
        return $this->applicationId;
    }

    /**
     * Name the application without requiring copy entries.
     *
     * @return string
     */
    public function label(): string
    {
        return ucfirst($this->applicationId);
    }

    /**
     * Name the application's hosting product without requiring copy entries.
     *
     * @return string
     */
    public function hostingLabel(): string
    {
        return $this->label().' Hosting';
    }

    /**
     * Describe the application without requiring copy entries.
     *
     * @return string
     */
    public function description(): string
    {
        return $this->label().' test application.';
    }

    /**
     * Operations available to this application's sites.
     *
     * @return array<int, string>
     */
    public function capabilities(): array
    {
        return $this->applicationCapabilities;
    }
}
