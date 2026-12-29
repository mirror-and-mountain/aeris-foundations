<?php

namespace MM\Aeris\Api\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ApiToken extends Model
{
    public const CATEGORIES = ['organizations', 'users'];

    protected $fillable = ['label', 'abilities'];

    protected $hidden = ['token_hash'];

    /**
     * Cast permissions and usage metadata.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['abilities' => 'array', 'last_used_at' => 'datetime', 'rotated_at' => 'datetime'];
    }

    /**
     * List supported permissions.
     *
     * @return array<string>
     */
    public static function supportedAbilities(): array
    {
        return ['organizations:read', 'organizations:write', 'users:read', 'users:write'];
    }

    /**
     * Issue a portal-wide credential, returning its secret only once.
     *
     * @param  string  $label  Operator-facing label.
     * @param  array<string>  $abilities  Granted permissions.
     * @return array{token: static, secret: string}
     */
    public static function issue(string $label, array $abilities): array
    {
        Validator::make(compact('label', 'abilities'), [
            'label' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', 'distinct', Rule::in(static::supportedAbilities())],
        ])->validate();
        $secret = 'aeris_'.bin2hex(random_bytes(32));
        $token = new static(['label' => $label, 'abilities' => $abilities]);
        $token->forceFill(['token_hash' => hash('sha256', $secret), 'prefix' => substr($secret, 0, 14)])->saveOrFail();

        return ['token' => $token, 'secret' => $secret];
    }

    /**
     * Replace the secret, invalidating the previous one immediately.
     *
     * @return string The new secret, shown once.
     */
    public function rotate(): string
    {
        return DB::transaction(function (): string {
            $token = static::query()->lockForUpdate()->findOrFail($this->id);
            $secret = 'aeris_'.bin2hex(random_bytes(32));
            $token->forceFill([
                'token_hash' => hash('sha256', $secret), 'prefix' => substr($secret, 0, 14),
                'rotated_at' => now(), 'last_used_at' => null,
            ])->saveOrFail();
            $this->setRawAttributes($token->getAttributes(), true);

            return $secret;
        });
    }

    /**
     * Whether the token grants a permission; write access includes read access.
     *
     * @param  string  $ability  Required permission.
     * @return bool
     */
    public function allows(string $ability): bool
    {
        if (! in_array($ability, static::supportedAbilities(), true)) {
            return false;
        }

        return in_array($ability, $this->abilities, true)
            || (str_ends_with($ability, ':read') && in_array(substr($ability, 0, -5).':write', $this->abilities, true));
    }
}
