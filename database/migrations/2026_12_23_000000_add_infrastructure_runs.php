<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keep dispatch attempts separate from actual worker inventory.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('infrastructure_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('worker_pool_id')->constrained();
            $table->string('repository');
            $table->string('workflow');
            $table->string('ref');
            $table->string('environment');
            $table->string('profile', 64);
            $table->string('private_address', 18);
            $table->boolean('preflight');
            $table->unsignedBigInteger('run_id')->nullable();
            $table->string('status', 32);
            $table->timestamps();
        });
    }

    /**
     * Remove local history without changing remote runs.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('infrastructure_runs');
    }
};
