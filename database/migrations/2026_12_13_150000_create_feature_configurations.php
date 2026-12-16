<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create isolated operator and organization extension configuration.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('feature_configurations', function (Blueprint $table): void {
            $table->id();
            $table->string('feature', 120);
            $table->string('scope_key', 48);
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('settings');
            $table->timestamps();
            $table->unique(['feature', 'scope_key']);
        });
    }

    /**
     * Remove extension configuration without touching feature-owned domain data.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('feature_configurations');
    }
};
