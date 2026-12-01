<?php

namespace MM\Aeris\Support;

use InvalidArgumentException;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\User;

class Models
{
    /**
     * Resolve the portal account model, retaining the package's authorization contract.
     *
     * @return class-string<PortalUser>
     */
    public static function portalUser(): string
    {
        return self::resolve('portal_user', PortalUser::class);
    }

    /**
     * Resolve the application user model.
     *
     * @return class-string<User>
     */
    public static function user(): string
    {
        return self::resolve('user', User::class);
    }

    /**
     * Resolve the organization model.
     *
     * @return class-string<Organization>
     */
    public static function organization(): string
    {
        return self::resolve('organization', Organization::class);
    }

    /**
     * Validate configured models before they are used for querying or authentication.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  string  $key  The configured model key.
     * @param  class-string<T>  $base  The required base model.
     * @return class-string<T>
     */
    private static function resolve(string $key, string $base): string
    {
        $class = config('aeris.models.'.$key, $base);
        if (! is_string($class) || ! is_a($class, $base, true)) {
            throw new InvalidArgumentException('aeris.models.'.$key.' must extend '.$base.'.');
        }

        return $class;
    }
}
