<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add optional contacts for users who need portal support.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->string('support_email', 254)->nullable();
            $table->text('support_url')->nullable();
        });
    }

    /**
     * Remove the portal support contacts.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->dropColumn(['support_email', 'support_url']);
        });
    }
};
