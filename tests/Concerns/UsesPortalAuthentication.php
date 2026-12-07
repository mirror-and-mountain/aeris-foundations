<?php

namespace Tests\Concerns;

use MM\Aeris\Users\Models\User;

trait UsesPortalAuthentication
{
    protected function setUpPortalAuthentication(): void
    {
        // Package migrations use the same test connection as application data.
    }

    protected function signInManager(): User
    {
        config(['aeris.management_require_mfa' => false]);
        $manager = User::create([
            'name' => 'Manager',
            'role' => 'super_admin',
            'email' => 'manager@example.test',
            'password' => 'example-password',
        ]);
        $this->actingAs($manager, 'web');

        return $manager;
    }
}
