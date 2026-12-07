<?php

namespace MM\Aeris\Auth\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidUserPassword implements ValidationRule
{
    /**
     * Reject inputs bcrypt cannot hash safely.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  Closure  $fail
     * @return void
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > 72) {
            $fail('The :attribute must not exceed 72 bytes.');
        }
        if (is_string($value) && str_contains($value, "\0")) {
            $fail('The :attribute must not contain null bytes.');
        }
    }
}
