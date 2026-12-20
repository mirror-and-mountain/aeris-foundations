<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist authenticated connector events independently of GitHub status.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->string('operation', 32)->default('preview');
            $table->string('provisioning_phase', 32)->nullable();
        });
        Schema::create('infrastructure_run_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('infrastructure_run_id')->constrained('infrastructure_runs')->restrictOnDelete();
            $table->string('phase', 32);
            $table->text('payload');
            $table->timestamp('created_at');
            $table->unique(['infrastructure_run_id', 'phase']);
        });
    }

    /**
     * Remove the local event journal without touching provider infrastructure.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('infrastructure_run_events');
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->dropColumn(['operation', 'provisioning_phase']);
        });
    }
};
