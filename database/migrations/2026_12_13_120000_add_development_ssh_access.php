<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Retain public key enrollment and ownership of native SSH DNS records.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->json('ssh_public_keys')->nullable();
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
     * Remove the development access metadata.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('cloudflare_ssh_hostnames');
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->dropColumn('ssh_public_keys');
        });
    }
};
