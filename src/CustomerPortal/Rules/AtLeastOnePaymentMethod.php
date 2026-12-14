<?php

namespace MM\Aeris\CustomerPortal\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use MM\Aeris\Support\Copy;

class AtLeastOnePaymentMethod implements DataAwareRule, ValidationRule
{
    /**
     * Run even when the checkbox is unchecked and therefore absent.
     *
     * @var bool
     */
    public $implicit = true;

    /**
     * Submitted settings data.
     *
     * @var array<string, mixed>
     */
    private array $data = [];

    /**
     * Receive all submitted data so both payment checkboxes can be compared.
     *
     * @param  array<string, mixed>  $data  Submitted request data.
     * @return static
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Require card subscriptions, invoices or both to remain available.
     *
     * @param  string  $attribute  Validated attribute.
     * @param  mixed  $value  Invoice checkbox value.
     * @param  Closure  $fail  Failure callback.
     * @return void
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $subscription = $this->data['feature_settings']['allow_pay_by_subscription'] ?? false;
        if (! filter_var($value, FILTER_VALIDATE_BOOL) && ! filter_var($subscription, FILTER_VALIDATE_BOOL)) {
            $fail(Copy::text('pages.customer-portals.payment-method-required'));
        }
    }
}
