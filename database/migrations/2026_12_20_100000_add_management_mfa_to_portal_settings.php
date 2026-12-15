<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store the management MFA requirement as a portal setting.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->boolean('management_require_mfa')->default(false);
        });
    }

    /**
     * Remove the management MFA setting.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->dropColumn('management_require_mfa');
        });
    }
};
