<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_recoveries', function (Blueprint $table): void {
            $table->unsignedBigInteger('operation_generation')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('site_recoveries', function (Blueprint $table): void {
            $table->dropColumn('operation_generation');
        });
    }
};
