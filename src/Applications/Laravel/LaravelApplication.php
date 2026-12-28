<?php

namespace MM\Aeris\Applications\Laravel;

use MM\Aeris\Applications\Application;

/**
 * A standard Laravel application with its queue worker and scheduler.
 */
class LaravelApplication extends Application
{
    public const ID = 'laravel';

    /**
     * Stable Laravel identifier.
     *
     * @return string
     */
    public function id(): string
    {
        return self::ID;
    }
}
