<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class V1SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_v1_creates_the_complete_schema_on_one_connection_without_legacy_tables(): void
    {
        $this->assertFalse(Schema::hasTable('portal_users'));
        $this->assertTrue(Schema::hasColumns('users', ['role', 'two_factor_secret']));
        $this->assertTrue(Schema::hasColumns('users', ['two_factor_secret', 'email_verified_at']));
        $this->assertTrue(Schema::hasColumns('site_environments', ['pending_url', 'worker_action_pending', 'title']));
        $this->assertTrue(Schema::hasColumn('site_sync_runs', 'cancel_requested'));
        $this->assertFalse(Schema::hasColumn('site_sync_runs', 'temporary_ssh'));
        $this->assertTrue(Schema::hasColumns('cloudflare_hostnames', ['site_environment_id', 'target_hostname']));
        $this->assertFalse(Schema::hasTable('management_users'));
        $this->assertFalse(Schema::hasTable('customer_social_accounts'));
    }
}
