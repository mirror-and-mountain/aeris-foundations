<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Associate custom hostname reservations with their target environment.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('cloudflare_hostnames', function (Blueprint $table): void {
            $table->foreignId('site_environment_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('target_hostname', 253)->nullable();
        });
    }

    /**
     * Remove the environment association.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('cloudflare_hostnames', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('site_environment_id');
            $table->dropColumn('target_hostname');
        });
    }
};
