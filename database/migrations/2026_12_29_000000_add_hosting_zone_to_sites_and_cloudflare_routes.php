<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->string('cloudflare_zone_id', 32)->nullable());
        Schema::table('cloudflare_routes', fn (Blueprint $table) => $table->string('zone_id', 32)->nullable());
    }

    public function down(): void
    {
        Schema::table('cloudflare_routes', fn (Blueprint $table) => $table->dropColumn('zone_id'));
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('cloudflare_zone_id'));
    }
};
