<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create an operator-editable, initially inactive machine-size catalog.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('provider_size_catalog', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('currency', 3)->nullable();
            $table->unsignedBigInteger('version')->default(0);
        });
        DB::table('provider_size_catalog')->insert(['id' => 1]);
        Schema::create('provider_sizes', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 100);
            $table->string('name', 100);
            $table->string('package_id', 100)->nullable();
            $table->unsignedInteger('memory_gb');
            $table->unsignedInteger('cpu_cores');
            $table->unsignedInteger('storage_gb');
            $table->string('usage', 32);
            $table->unsignedInteger('max_environments');
            $table->unsignedBigInteger('monthly_cost');
            $table->unsignedBigInteger('monthly_price')->nullable();
            $table->unsignedBigInteger('yearly_price')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Remove the unused catalog.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('provider_sizes');
        Schema::dropIfExists('provider_size_catalog');
    }
};
