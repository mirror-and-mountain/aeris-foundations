<?php

namespace MM\Aeris\Features;

final readonly class Form
{
    /**
     * Define fields rendered using Aeris' existing form styles.
     *
     * @param  string  $id  Form identifier; native forms are user, organization and site.
     * @param  string  $title  Display title.
     * @param  array<string, array<string, mixed>>  $fields  Existing Aeris field definitions.
     * @return void
     */
    public function __construct(public string $id, public string $title, public array $fields = []) {}
}
