<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record the separate operator issuer without conflating customer identities.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_invitations', function (Blueprint $table): void {
            $table->string('issuer_type', 16)->default('customer');
            $table->foreignId('operator_invited_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Remove operator invitation ownership.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_invitations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('operator_invited_by');
            $table->dropColumn('issuer_type');
        });
    }
};
