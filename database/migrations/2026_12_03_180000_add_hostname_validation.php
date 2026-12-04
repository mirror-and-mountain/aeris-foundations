<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Retain DNS instructions and successful readiness checks.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('cloudflare_hostnames', function (Blueprint $table): void {
            $table->json('validation')->nullable();
            $table->timestamp('validated_at')->nullable();
        });
    }

    /**
     * Remove the saved validation metadata.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('cloudflare_hostnames', function (Blueprint $table): void {
            $table->dropColumn(['validation', 'validated_at']);
        });
    }
};
