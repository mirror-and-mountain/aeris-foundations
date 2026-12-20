<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store the instance currency and its durable sale lock.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('instance_currency', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('currency', 3);
            $table->timestamp('locked_at')->nullable();
        });
        $draftCurrency = DB::table('provider_size_catalog')->where('id', 1)->value('currency');
        $sold = DB::table('service_subscriptions')->whereNotNull('stripe_subscription_id')->exists()
            || DB::table('portal_purchases')->whereNotNull('payment_confirmed_at')->exists();
        DB::table('instance_currency')->insert(['id' => 1, 'currency' => $draftCurrency ?? 'USD',
            'locked_at' => $sold ? now() : null]);
    }

    /**
     * Remove the instance currency setting.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('instance_currency');
    }
};
