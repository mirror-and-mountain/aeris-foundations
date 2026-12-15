<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record which registered service type each plan sells.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->string('service_type', 120)->default('wordpress-hosting')->after('id')->index();
        });
    }

    /**
     * Remove plan service types.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_plans', function (Blueprint $table): void {
            $table->dropIndex(['service_type']);
            $table->dropColumn('service_type');
        });
    }
};
