<?php

namespace MM\Aeris\Api\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Models\OrganizationWorkerAssignment;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Models\WorkerConnection;

class ApiToken extends Model
{
    protected $fillable = ['organization_id', 'label', 'abilities'];

    protected $hidden = ['token_hash'];

    /**
     * Cast ownership, permissions and usage metadata.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['organization_id' => 'string', 'abilities' => 'array', 'last_used_at' => 'datetime', 'rotated_at' => 'datetime'];
    }

    /**
     * List supported permissions for one ownership boundary.
     *
     * @param  bool  $organization  Whether the credential belongs to one organization.
     * @return array<string>
     */
    public static function supportedAbilities(bool $organization): array
    {
        return [...($organization ? [] : ['users:read', 'users:write', 'workers:write', 'demos:read', 'demos:write']), 'workers:read',
            'organizations:read', 'organizations:write', 'sites:read', 'sites:write',
            'domains:read', 'domains:write', 'webhooks:read', 'webhooks:write'];
    }

    /**
     * Issue a credential whose plaintext exists only in this return value.
     *
     * @param  string  $label  The editable display label.
     * @param  array<string>  $abilities  Explicitly selected resource permissions.
     * @param  string|null  $organizationId  Null for a portal-wide credential.
     * @return array{token: ApiToken, secret: string}
     */
    public static function issue(string $label, array $abilities, ?string $organizationId = null): array
    {
        Validator::make(compact('label', 'abilities'), [
            'label' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', 'distinct', Rule::in(static::supportedAbilities($organizationId !== null))],
        ])->validate();
        $secret = 'aeris_'.bin2hex(random_bytes(32));
        $token = new static(['label' => $label, 'organization_id' => $organizationId, 'abilities' => $abilities]);
        $token->forceFill(['token_hash' => hash('sha256', $secret), 'prefix' => substr($secret, 0, 14)])->saveOrFail();

        return ['token' => $token, 'secret' => $secret];
    }

    /**
     * Replace the credential atomically without changing its ownership or permissions.
     *
     * @return string The replacement plaintext, never stored for later retrieval.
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
     * Check resource permissions; write includes read but never user access for org keys.
     *
     * @param  string  $ability  The endpoint's required permission.
     * @return bool
     */
    public function allows(string $ability): bool
    {
        if (! in_array($ability, static::supportedAbilities($this->organization_id !== null), true)) {
            return false;
        }

        return in_array($ability, $this->abilities, true)
            || (str_ends_with($ability, ':read') && in_array(substr($ability, 0, -5).':write', $this->abilities, true));
    }

    /**
     * Restrict site lookups, including nested environments, to this principal's owner.
     *
     * @return Builder<Site>
     */
    public function sitesQuery(): Builder
    {
        return Site::query()->when($this->organization_id !== null,
            fn (Builder $query) => $query->where('organization_id', $this->organization_id));
    }

    /**
     * Restrict organization inventories without relying on a browser account.
     *
     * @return Builder<Organization>
     */
    public function organizationsQuery(): Builder
    {
        return Models::organization()::query()->when($this->organization_id !== null,
            fn (Builder $query) => $query->whereKey($this->organization_id));
    }

    /**
     * Expose only workers currently assigned to an organization-owned credential.
     *
     * @return Builder<WorkerConnection>
     */
    public function workersQuery(): Builder
    {
        return WorkerConnection::query()->when($this->organization_id !== null, fn (Builder $query) => $query->whereIn('id',
            OrganizationWorkerAssignment::query()->select('worker_connection_id')->where('organization_id', $this->organization_id)));
    }
}
