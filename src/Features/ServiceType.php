<?php

namespace MM\Aeris\Features;

use Closure;
use Illuminate\Support\Str;

final readonly class ServiceType
{
    /**
     * Describe a purchasable service whose plans operators publish to Stripe and customers subscribe to.
     *
     * @param  string  $id  Stable identifier stored on plans and subscriptions.
     * @param  string  $title  Service name, such as WordPress Hosting.
     * @param  string  $plansTitle  Plan list tab title.
     * @param  string  $planTitle  Singular plan noun used in buttons and headings.
     * @param  string  $prefix  Name prefix applied to every plan of this type in Aeris and Stripe.
     * @param  string  $planForm  Namespaced partial rendering the type's plan specification fields.
     * @param  Closure  $validate  Validate the specification, receiving the request and returning plan attributes.
     * @param  Closure  $describe  Build the Stripe product description from plan attributes.
     * @param  Closure  $summary  Summarise a plan's specification as display lines.
     * @param  Closure|null  $formData  Extra plan form view data, receiving the plan.
     * @param  array<int, Setting>  $settings  Operator settings that apply only to this service.
     * @param  string|null  $provisionRoute  Operator route that provisions this service for a customer organization.
     * @param  Closure|null  $enabled  Optional availability gate for new service orders.
     * @return void
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $plansTitle,
        public string $planTitle,
        public string $prefix,
        public string $planForm,
        public Closure $validate,
        public Closure $describe,
        public Closure $summary,
        public ?Closure $formData = null,
        public array $settings = [],
        public ?string $provisionRoute = null,
        public ?Closure $enabled = null,
    ) {}

    /**
     * Apply the type prefix once, so the plan name identifies its service in Aeris and Stripe.
     *
     * @param  string  $name  Name entered by the operator, with or without the prefix.
     * @return string
     */
    public function planName(string $name): string
    {
        return $this->prefix.': '.$this->baseName($name);
    }

    /**
     * Remove the type prefix for editing.
     *
     * @param  string|null  $name  Stored plan name.
     * @return string
     */
    public function baseName(?string $name): string
    {
        $name = trim((string) $name);
        while (Str::startsWith(Str::lower($name), Str::lower($this->prefix.':'))) {
            $name = trim(mb_substr($name, mb_strlen($this->prefix) + 1));
        }

        return $name;
    }
}
