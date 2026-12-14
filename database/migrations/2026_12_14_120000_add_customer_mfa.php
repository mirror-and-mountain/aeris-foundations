<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add customer MFA enrollment and organization policy fields.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_users', function (Blueprint $table): void {
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });
        Schema::table('organizations', fn (Blueprint $table) => $table->boolean('require_customer_mfa')->default(false));
    }

    /**
     * Remove customer MFA enrollment and policy fields.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('require_customer_mfa'));
        Schema::table('portal_users', fn (Blueprint $table) => $table->dropColumn([
            'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at',
        ]));
    }
};
