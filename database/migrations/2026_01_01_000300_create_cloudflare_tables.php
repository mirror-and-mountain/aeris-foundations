<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create Cloudflare tunnel, route, custom hostname and SSH hostname records.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('cloudflare_tunnels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('worker_connection_id')->unique()->constrained()->restrictOnDelete();
            $table->char('account_id', 32);
            $table->uuid('request_key')->unique();
            $table->string('name', 64)->unique();
            $table->uuid('remote_id')->nullable();
            $table->string('state', 32);
            $table->timestamps();
            $table->unique(['account_id', 'remote_id']);
        });
        Schema::create('cloudflare_deployments', function (Blueprint $table): void {
            $table->id();
            $table->string('worker_key')->unique();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('account_id', 32);
            $table->string('zone_id', 32);
            $table->uuid('tunnel_id')->nullable();
            $table->string('name');
            $table->string('state')->default('creating');
            $table->text('error')->nullable();
            $table->timestamps();
        });
        Schema::create('cloudflare_routes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cloudflare_deployment_id')->constrained()->restrictOnDelete();
            $table->foreignId('site_environment_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind')->default('site');
            $table->string('hostname')->unique();
            $table->string('origin');
            $table->json('origin_request')->nullable();
            $table->string('dns_id')->nullable();
            $table->string('state')->default('pending');
            $table->text('error')->nullable();
            $table->timestamps();
        });
        Schema::create('cloudflare_hostnames', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_domain_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('site_environment_id')->nullable()->constrained()->restrictOnDelete();
            $table->char('zone_id', 32);
            $table->uuid('request_key')->unique();
            $table->uuid('remote_id')->nullable();
            $table->string('target_hostname', 253)->nullable();
            $table->string('state', 32);
            $table->json('validation')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();
            $table->unique(['zone_id', 'remote_id']);
        });
        Schema::create('cloudflare_ssh_hostnames', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_environment_id')->unique()->constrained()->restrictOnDelete();
            $table->string('zone_id', 32);
            $table->string('hostname', 253)->unique();
            $table->string('record_type', 5);
            $table->string('target', 253);
            $table->string('pending_target', 253)->nullable();
            $table->string('pending_record_type', 5)->nullable();
            $table->string('dns_id', 32)->nullable();
            $table->string('state', 32);
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Drop the Cloudflare tables.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['cloudflare_ssh_hostnames', 'cloudflare_hostnames', 'cloudflare_routes', 'cloudflare_deployments',
            'cloudflare_tunnels'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
