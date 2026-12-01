<?php

namespace Tests\Concerns;

use MM\Aeris\Models\PortalUser;

trait UsesPortalAuthentication
{
    protected function setUpPortalAuthentication(): void
    {
        // Package migrations use the same test connection as application data.
    }

    protected function signInManager(): PortalUser
    {
        config(['aeris.management_require_mfa' => false]);
        $manager = PortalUser::create([
            'name' => 'Manager',
            'email' => 'manager@example.test',
            'password' => 'example-password',
        ]);
        $this->actingAs($manager, 'management');

        return $manager;
    }
}
