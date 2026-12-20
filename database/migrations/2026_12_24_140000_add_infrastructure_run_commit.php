<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record the exact connector commit GitHub ran, alongside the operator's requested branch or tag.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->string('commit_sha', 40)->nullable();
        });
    }

    /**
     * Remove the recorded connector commit.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->dropColumn('commit_sha');
        });
    }
};
