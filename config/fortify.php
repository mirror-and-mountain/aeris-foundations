<?php

use Laravel\Fortify\Features;

return [
    'guard' => 'management',
    'home' => '/management',
    'redirects' => [
        'logout' => '/management/login',
        'password-confirmation' => '/management/security',
    ],
    'features' => [
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]),
    ],
];
