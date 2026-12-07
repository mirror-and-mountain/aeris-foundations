<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track independent queue consumers without relying on the queue itself.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('queue_worker_heartbeats', function (Blueprint $table): void {
            $table->uuid('worker_id');
            $table->string('connection');
            $table->string('queue');
            $table->string('host_signature', 64);
            $table->unsignedInteger('pid');
            $table->string('process_token')->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamp('busy_until')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->primary(['worker_id', 'connection', 'queue']);
            $table->index(['connection', 'queue', 'last_seen_at']);
        });
    }

    /**
     * Remove queue telemetry without modifying queued jobs.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('queue_worker_heartbeats');
    }
};
