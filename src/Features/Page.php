<?php

namespace MM\Aeris\Features;

use Closure;

final readonly class Page
{
    /**
     * Declare a guarded page or an existing native navigation entry.
     *
     * @param  string  $id  Identifier within the feature.
     * @param  string  $title  Navigation and page title.
     * @param  string  $view  Namespaced content view, without a layout.
     * @param  Scope  $scope  Authentication and ownership boundary.
     * @param  string  $section  settings, workspace, services or organization navigation.
     * @param  string|null  $route  Existing native route, when applicable.
     * @param  Closure|null  $visible  Additional authorization, receiving request and organization.
     * @param  Closure|null  $data  View data, resolved only after authorization.
     * @param  string  $icon  Shared SVG sprite name for navigation.
     * @return void
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $view = '',
        public Scope $scope = Scope::Operator,
        public string $section = 'settings',
        public ?string $route = null,
        public ?Closure $visible = null,
        public ?Closure $data = null,
        public string $icon = 'settings',
    ) {}
}
