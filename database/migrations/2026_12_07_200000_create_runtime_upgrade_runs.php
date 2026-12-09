<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist approved runtime migrations and their group placement.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('runtime_upgrade_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->foreignId('site_environment_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('worker_connection_id');
            $table->string('worker_site_slug', 41);
            $table->string('version', 128);
            $table->string('reference');
            $table->string('previous_version', 128);
            $table->string('previous_reference');
            $table->json('placement');
            $table->string('state');
            $table->string('phase');
            $table->string('outcome')->nullable();
            $table->uuid('recovery_id')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'state']);
        });
    }

    /**
     * Remove the runtime migration journal.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('runtime_upgrade_runs');
    }
};
