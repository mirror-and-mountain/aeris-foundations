<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store independent portal and organization credentials without recoverable secrets.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('label', 100);
            $table->string('token_hash', 64)->unique();
            $table->string('prefix', 14);
            $table->json('abilities');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('rotated_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Remove API credentials without changing portal accounts or organizations.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('api_tokens');
    }
};
