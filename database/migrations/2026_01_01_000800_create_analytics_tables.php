<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the Umami accounts Aeris provisions for operators and customers.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('analytics_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('account_type', 16);
            $table->unsignedBigInteger('account_id');
            $table->uuid('umami_user_id')->unique();
            $table->string('username', 64)->unique();
            $table->text('password');
            $table->string('role', 16);
            $table->char('synced_hash', 64)->nullable();
            $table->timestamps();
            $table->unique(['account_type', 'account_id']);
        });
    }

    /**
     * Drop the provisioned analytics accounts.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('analytics_accounts');
    }
};
