<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keep backup ownership and source details after site or environment deletion.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('site_backups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUlid('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUlid('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_environment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('worker_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('worker_site_slug', 41);
            $table->string('site_slug', 41);
            $table->string('environment', 32);
            $table->string('state')->default('queued');
            $table->string('phase')->default('queued');
            $table->unsignedBigInteger('size')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->boolean('worker_cleanup_pending')->default(false);
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'state']);
            $table->index(['site_environment_id', 'state']);
        });
    }

    /**
     * Remove backup inventory tracking.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('site_backups');
    }
};
