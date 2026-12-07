<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add encrypted per-worker bundle identities and certificate metadata.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->text('tls_identity')->nullable();
            $table->string('source_version')->nullable();
            $table->string('bundle_platform')->nullable();
            $table->timestamp('tls_expires_at')->nullable();
        });
    }

    /**
     * Remove bundle identity fields.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('worker_connections', function (Blueprint $table): void {
            $table->dropColumn(['tls_identity', 'source_version', 'bundle_platform', 'tls_expires_at']);
        });
    }
};
