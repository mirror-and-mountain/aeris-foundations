<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the customer VS Code policy and track automatic plan environment creation.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->boolean('allow_customer_vscode')->default(false);
        });
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->timestamp('plan_environments_completed_at')->nullable();
            $table->timestamp('plan_environments_retry_at')->nullable();
        });
        DB::table('portal_site_requests')->whereNotNull('site_id')->update(['plan_environments_completed_at' => now()]);
    }

    /**
     * Remove the customer VS Code policy and plan environment tracking.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->dropColumn(['plan_environments_completed_at', 'plan_environments_retry_at']);
        });
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropColumn('allow_customer_vscode');
        });
    }
};
