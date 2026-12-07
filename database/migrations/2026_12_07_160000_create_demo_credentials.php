<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store temporary encrypted credentials independently of job payloads.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('demo_credentials', function (Blueprint $table): void {
            $table->uuid('demo_id')->primary();
            $table->foreignId('api_token_id')->constrained()->cascadeOnDelete();
            $table->text('ciphertext')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Remove the temporary credential store.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('demo_credentials');
    }
};
