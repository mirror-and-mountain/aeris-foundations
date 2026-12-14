<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link Stripe customers to verified portal users and allow scoped organizations to share them.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_billing_accounts', function (Blueprint $table): void {
            $table->dropUnique('portal_billing_accounts_stripe_customer_id_unique');
            $table->index('stripe_customer_id');
        });
        Schema::create('portal_stripe_customers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portal_user_id')->constrained('portal_users')->cascadeOnDelete();
            $table->string('stripe_customer_id')->unique();
            $table->string('verified_email', 254);
            $table->timestamps();
            $table->unique(['portal_user_id', 'verified_email']);
        });
    }

    /**
     * Restore organization-specific Stripe customer identities.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('portal_stripe_customers');
        Schema::table('portal_billing_accounts', function (Blueprint $table): void {
            $table->dropIndex('portal_billing_accounts_stripe_customer_id_index');
            $table->unique('stripe_customer_id');
        });
    }
};
