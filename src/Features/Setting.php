<?php

namespace MM\Aeris\Features;

final readonly class Setting
{
    /**
     * Declare a setting within an explicit operator or organization scope.
     *
     * @param  string  $key  Stable field identifier.
     * @param  string  $label  Display label.
     * @param  array<int, mixed>  $rules  Laravel validation rules.
     * @param  mixed  $default  Value before configuration.
     * @param  string  $type  Aeris input type.
     * @param  Scope  $scope  Storage and authorization scope.
     * @param  bool  $secret  Mask the input and retain existing secrets when left empty.
     * @param  string  $help  Plain-text guidance.
     * @param  array<string, string>  $options  Allowed values and labels for a select.
     * @return void
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $rules,
        public mixed $default = null,
        public string $type = 'text',
        public Scope $scope = Scope::Operator,
        public bool $secret = false,
        public string $help = '',
        public array $options = [],
    ) {}
}
