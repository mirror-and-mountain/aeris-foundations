<?php

namespace MM\Aeris\Features;

final readonly class Guide
{
    /**
     * Declare help content rendered within an already authorized page.
     *
     * @param  string  $id  Globally namespaced guide identifier.
     * @param  string  $title  Help-panel title.
     * @param  string  $view  Namespaced guide content view.
     * @return void
     */
    public function __construct(public string $id, public string $title, public string $view) {}
}
