<?php

namespace MM\Aeris\Support;

use InvalidArgumentException;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Users\Models\User;

class Models
{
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
