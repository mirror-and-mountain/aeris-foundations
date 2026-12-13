<?php

namespace MM\Aeris\Features;

use Closure;

final readonly class Card
{
    /**
     * Contribute a content view to an Aeris card slot.
     *
     * @param  string  $id  Identifier within the feature.
     * @param  string  $view  Namespaced card content view.
     * @param  string  $slot  Named placement, such as dashboard or organization.
     * @param  Scope  $scope  Required authentication and ownership boundary.
     * @param  Closure|null  $visible  Additional authorization predicate.
     * @param  Closure|null  $data  Authorized view-data factory.
     * @return void
     */
    public function __construct(
        public string $id,
        public string $view,
        public string $slot = 'dashboard',
        public Scope $scope = Scope::Operator,
        public ?Closure $visible = null,
        public ?Closure $data = null,
    ) {}
}
