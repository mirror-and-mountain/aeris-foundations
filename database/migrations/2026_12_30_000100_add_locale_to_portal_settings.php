<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_settings', fn (Blueprint $table) => $table->string('locale', 5)->nullable());
    }

    public function down(): void
    {
        Schema::table('portal_settings', fn (Blueprint $table) => $table->dropColumn('locale'));
    }
};
