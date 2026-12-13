<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store customer-owned keys and durable reconciliation state.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->boolean('allow_customer_ssh')->default(false));
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->boolean('ssh_reconcile_pending')->default(false);
            $table->boolean('ssh_shutdown_pending')->default(false);
            $table->text('ssh_reconcile_error')->nullable();
        });
        Schema::create('portal_ssh_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portal_user_id')->constrained('portal_users')->cascadeOnDelete();
            $table->foreignId('site_environment_id')->constrained()->cascadeOnDelete();
            $table->json('public_keys');
            $table->timestamps();
            $table->unique(['portal_user_id', 'site_environment_id']);
        });
    }

    /**
     * Remove customer SSH state.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('portal_ssh_keys');
        Schema::table('site_environments', fn (Blueprint $table) => $table->dropColumn(['ssh_reconcile_pending', 'ssh_shutdown_pending', 'ssh_reconcile_error']));
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('allow_customer_ssh'));
    }
};
