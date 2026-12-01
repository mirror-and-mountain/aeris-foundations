<?php

namespace MM\Aeris\Forms;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;

class FormFields
{
    /**
     * Resolve explicitly configured fields for this operation and authenticated realm.
     *
     * @param  string  $form  portal_user, user or organization.
     * @param  string  $operation  create or update.
     * @param  Request  $request  The already authorized request.
     * @return array<string, array<string, mixed>>
     */
    public function fields(string $form, string $operation, Request $request): array
    {
        if (! in_array($form, ['portal_user', 'user', 'organization'], true) || ! in_array($operation, ['create', 'update'], true)) {
            throw new InvalidArgumentException('Unknown Aeris form or operation.');
        }
        $fields = config('aeris.forms.'.$form, []);
        if (! is_array($fields)) {
            throw new InvalidArgumentException('Aeris form fields must be a named array.');
        }
        $realm = $request->is('management', 'management/*') ? 'portal' : 'user';
        foreach ($fields as $name => $field) {
            if (! is_string($name) || ! preg_match('/\A[a-z][a-z0-9_]*\z/', $name)
                || in_array($name, [
                    'id', 'name', 'email', 'password', 'password_confirmation', 'role', 'slug',
                    'remember_token', 'email_verified_at', 'two_factor_secret', 'two_factor_recovery_codes',
                    'two_factor_confirmed_at', 'require_mfa', 'domain_limit', 'site_limit',
                    'organization_id', 'user_id', 'portal_user_id', 'created_at', 'updated_at',
                ], true) || ! is_array($field)
                || ! is_string($field['label'] ?? null)
                || ! in_array($field['type'] ?? 'text', ['text', 'email', 'number', 'date', 'textarea', 'select', 'checkbox'], true)
                || ! is_array($field['rules'] ?? null)
                || ! is_array($field['operations'] ?? [])
                || ! is_array($field['realms'] ?? [])) {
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
        $rules = [];
        foreach ($this->fields($form, $operation, $request) as $name => $field) {
            $rules[$name] = $field[$operation.'_rules'] ?? $field['rules'];
        }

        return $request->validate($rules);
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
