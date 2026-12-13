<?php

namespace MM\Aeris\Forms;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use MM\Aeris\Features\Features;

class FormFields
{
    /**
     * Resolve explicitly configured fields for this operation and authenticated realm.
     *
     * @param  string  $form  Native resource or registered package form.
     * @param  string  $operation  create or update.
     * @param  Request  $request  The already authorized request.
     * @return array<string, array<string, mixed>>
     */
    public function fields(string $form, string $operation, Request $request): array
    {
        if (! in_array($operation, ['create', 'update'], true)) {
            throw new InvalidArgumentException('Unknown Aeris form or operation.');
        }
        $features = app(Features::class);
        $definition = $features->form($form, $request);
        $configured = config('aeris.forms.'.$form, []);
        if (! is_array($configured)) {
            throw new InvalidArgumentException('Aeris form fields must be a named array.');
        }
        $fields = $features->applyFilters('forms.'.$form.'.fields', array_replace($definition->fields, $configured), $operation, $request);
        if (! is_array($fields)) {
            throw new InvalidArgumentException('Aeris field filters must return a named array.');
        }
        $realm = 'portal';
        $native = in_array($form, ['user', 'organization', 'site'], true);
        foreach ($fields as $name => $field) {
            if (! is_string($name) || ! preg_match('/\A[a-z][a-z0-9_]*\z/', $name)
                || ($native && in_array($name, [
                    'id', 'name', 'email', 'password', 'password_confirmation', 'role', 'slug',
                    'remember_token', 'email_verified_at', 'two_factor_secret', 'two_factor_recovery_codes',
                    'two_factor_confirmed_at', 'require_mfa', 'domain_limit', 'site_limit',
                    'organization_id', 'user_id', 'portal_user_id', 'created_at', 'updated_at',
                    'title', 'worker_connection_id', 'worker_site_slug', 'resource_plan', 'resources',
                    'resource_allocation', 'size', 'size_snapshot', 'port', 'auto_port', 'environment',
                    'admin_user', 'admin_email', 'admin_password', 'theme_source', 'theme_repository', 'theme_ref',
                    'reserve_all_environments', 'uptime_enabled', 'domain_id', 'status', 'url',
                    'emergency_stop_requested_at', 'emergency_stop_results', 'emergency_stop_revision',
                ], true)) || ! is_array($field)
                || ! is_string($field['label'] ?? null)
                || ! in_array($field['type'] ?? 'text', ['text', 'email', 'number', 'date', 'textarea', 'select', 'checkbox'], true)
                || ! is_array($field['rules'] ?? null)
                || ! is_array($field['operations'] ?? [])
                || ! is_array($field['realms'] ?? [])
                || (isset($field['view']) && ! is_string($field['view']))
                || (isset($field['options']) && ! is_array($field['options']))) {
                throw new InvalidArgumentException('Invalid or reserved Aeris extension field: '.(string) $name);
            }
            if (! in_array($operation, $field['operations'] ?? ['create', 'update'], true)
                || ! in_array($realm, $field['realms'] ?? ['portal', 'user'], true)) {
                unset($fields[$name]);
            }
        }

        return $fields;
    }

    /**
     * Validate extension attributes independently of core security-sensitive fields.
     *
     * @param  string  $form  The form resource.
     * @param  string  $operation  The create/update operation.
     * @param  Request  $request  The authorized request.
     * @return array<string, mixed>
     */
    public function validate(string $form, string $operation, Request $request): array
    {
        return $this->validateInput($form, $operation, $request->all(), $request);
    }

    /**
     * Validate stateless Livewire input using the same fields as ordinary requests.
     *
     * @param  string  $form  Native resource or registered form.
     * @param  string  $operation  Create/update operation.
     * @param  array<string, mixed>  $input  Untrusted submitted attributes.
     * @param  Request  $request  Authorized request context.
     * @return array<string, mixed>
     */
    public function validateInput(string $form, string $operation, #[\SensitiveParameter] array $input, Request $request): array
    {
        $rules = [];
        foreach ($this->fields($form, $operation, $request) as $name => $field) {
            $rules[$name] = $field[$operation.'_rules'] ?? $field['rules'];
        }

        return Validator::make($input, $rules)->validate();
    }

    /**
     * Persist only allowlisted, validated extension attributes on the same connection.
     *
     * @param  Model  $model  The core record with security-sensitive attributes already assigned.
     * @param  array<string, mixed>  $attributes  Extension attributes returned by validate().
     * @return void
     */
    public function save(Model $model, array $attributes): void
    {
        $model->forceFill($attributes)->saveOrFail();
    }
}
