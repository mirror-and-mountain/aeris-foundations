<?php

namespace MM\Aeris\Organizations\Services;

use Illuminate\Database\Eloquent\Model;

class BillingContact
{
    public const FIELDS = ['billing_name', 'billing_email', 'billing_address_line1', 'billing_address_line2',
        'billing_city', 'billing_postal_code', 'billing_state', 'billing_country'];

    /**
     * Validation rules for an organisation billing contact.
     *
     * @param  bool  $required  Whether name and email must be present.
     * @param  bool  $address  Whether postal address fields are accepted.
     * @return array<string, array<int, string>>
     */
    public function rules(bool $required = true, bool $address = true): array
    {
        $presence = $required ? 'required' : 'nullable';
        $rules = [
            'billing_name' => [$presence, 'string', 'max:100'],
            'billing_email' => [$presence, 'string', 'email', 'max:254'],
        ];
        if ($address) {
            $rules += [
                'billing_address_line1' => ['nullable', 'string', 'max:200'],
                'billing_address_line2' => ['nullable', 'string', 'max:200'],
                'billing_city' => ['nullable', 'string', 'max:100'],
                'billing_postal_code' => ['nullable', 'string', 'max:20'],
                'billing_state' => ['nullable', 'string', 'max:100'],
                'billing_country' => ['nullable', 'string', 'size:2', 'alpha'],
            ];
        }

        return $rules;
    }

    /**
     * Trim submitted values, store blanks as null and normalise the country code.
     *
     * @param  array<string, mixed>  $data  Validated billing contact input.
     * @return array<string, string|null>
     */
    public function normalize(array $data): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $value = is_string($data[$field]) ? trim($data[$field]) : null;
            $values[$field] = $value === '' ? null : $value;
        }
        if (isset($values['billing_country'])) {
            $values['billing_country'] = strtoupper($values['billing_country']);
        }
        if (isset($values['billing_email'])) {
            $values['billing_email'] = mb_strtolower($values['billing_email']);
        }

        return $values;
    }

    /**
     * Build Stripe customer fields from an organisation's billing contact.
     *
     * @param  Model  $organization  Organisation with billing contact columns.
     * @param  bool  $update  Whether to send empty strings so Stripe clears removed address fields.
     * @return array<string, mixed>
     */
    public function stripeFields(Model $organization, bool $update = false): array
    {
        $address = array_filter([
            'line1' => $organization->billing_address_line1, 'line2' => $organization->billing_address_line2,
            'city' => $organization->billing_city, 'postal_code' => $organization->billing_postal_code,
            'state' => $organization->billing_state, 'country' => $organization->billing_country,
        ], fn ($value) => $value !== null && $value !== '');
        $fields = ['name' => $organization->billing_name, 'email' => $organization->billing_email,
            'metadata' => ['aeris_organization_id' => (string) $organization->getKey()]];
        if ($update) {
            $fields['address'] = $address === [] ? '' : $address + ['line1' => '', 'line2' => '', 'city' => '',
                'postal_code' => '', 'state' => '', 'country' => ''];
        } elseif ($address !== []) {
            $fields['address'] = $address;
        }

        return $fields;
    }

    /**
     * Whether the organisation has the minimum contact required for billing.
     *
     * @param  Model  $organization  Organisation to inspect.
     * @return bool
     */
    public function complete(Model $organization): bool
    {
        return filled($organization->billing_name) && filled($organization->billing_email);
    }
}
