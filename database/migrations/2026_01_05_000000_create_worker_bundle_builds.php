<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track expiring queued builds without persisting plaintext credentials.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('worker_bundle_builds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('portal_user_id')->constrained('portal_users')->cascadeOnDelete();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->json('parameters');
            $table->string('state')->default('queued');
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    /**
     * Remove queued build tracking.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('worker_bundle_builds');
    }
};
