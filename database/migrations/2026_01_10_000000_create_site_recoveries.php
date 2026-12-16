<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track recoveries independently of queue attempts and retain their source backups.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('site_recoveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUlid('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind');
            $table->foreignId('destination_worker_id')->nullable()->constrained('worker_connections')->nullOnDelete();
            $table->string('state')->default('queued');
            $table->string('phase')->default('queued');
            $table->json('environments');
            $table->json('routing');
            $table->boolean('manual_routing_confirmed')->default(false);
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'state']);
            $table->index(['destination_worker_id', 'state']);
        });
        Schema::table('site_backups', function (Blueprint $table): void {
            $table->string('reservation_action')->default('backup');
            $table->boolean('keep_stopped')->default(false);
            $table->foreignUuid('site_recovery_id')->nullable()->constrained('site_recoveries')->nullOnDelete();
        });
    }

    /**
     * Remove recovery tracking before its referenced reservations.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('site_backups', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('site_recovery_id');
            $table->dropColumn(['reservation_action', 'keep_stopped']);
        });
        Schema::dropIfExists('site_recoveries');
    }
};
