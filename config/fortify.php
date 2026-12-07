<?php

use Laravel\Fortify\Features;

return [
    'guard' => 'web',
    'home' => '/',
    'redirects' => [
        'logout' => '/login',
        'password-confirmation' => '/security',
    ],
    'features' => [
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]),
    ],
];
