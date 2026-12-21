<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record an operator's provisioning outcome separately from GitHub's result.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->timestamp('operator_failed_at')->nullable();
            $table->string('operator_failure_reason', 500)->nullable();
            $table->string('operator_failure_by')->nullable();
        });
    }

    /**
     * Remove the operator-recorded outcome without changing connector results.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->dropColumn(['operator_failed_at', 'operator_failure_reason', 'operator_failure_by']);
        });
    }
};
