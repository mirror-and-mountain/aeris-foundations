<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->string('worker_action_pending', 80)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('site_environments')->whereRaw('length(worker_action_pending) > 16')->exists()) {
            throw new RuntimeException('Resolve environment action reservations before shrinking this column.');
        }
        Schema::table('site_environments', function (Blueprint $table): void {
            $table->string('worker_action_pending', 16)->nullable()->change();
        });
    }
};
