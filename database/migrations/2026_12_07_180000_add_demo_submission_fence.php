<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record the one permitted password-bearing worker submission.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('demo_credentials', function (Blueprint $table): void {
            $table->timestamp('submission_started_at')->nullable();
        });
    }

    /**
     * Remove the submission fence.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('demo_credentials', function (Blueprint $table): void {
            $table->dropColumn('submission_started_at');
        });
    }
};
