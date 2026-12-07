<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->json('backup_policies')->nullable();
        });
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->timestamp('scheduled_backup_attempted_at')->nullable();
            $table->text('scheduled_backup_error')->nullable();
        });
        Schema::table('site_backups', function (Blueprint $table): void {
            $table->string('provenance')->default('manual');
            $table->index(['site_environment_id', 'provenance', 'state'], 'backup_retention_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('site_backups', function (Blueprint $table): void {
            $table->dropIndex('backup_retention_lookup');
            $table->dropColumn('provenance');
        });
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->dropColumn(['scheduled_backup_attempted_at', 'scheduled_backup_error']);
        });
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->dropColumn('backup_policies');
        });
    }
};
