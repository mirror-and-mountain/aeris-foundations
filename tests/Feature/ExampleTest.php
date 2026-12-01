<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_experimental_portal_is_unavailable_when_disabled(): void
    {
        config(['services.aeris_worker.local_portal_enabled' => false]);
        $response = $this->get('/');

        $response->assertForbidden();
    }
}
