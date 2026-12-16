<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Replace personal alert preferences with explicit recipient groups.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('alert_recipient_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('scope')->unique();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('portal_membership_id')->nullable()->constrained('portal_memberships')->cascadeOnDelete();
            $table->string('audience', 20);
            $table->json('recipients');
            $table->json('events');
            $table->timestamps();
        });
        Schema::create('alert_recipient_group_sites', function (Blueprint $table): void {
            $table->foreignId('alert_recipient_group_id')->constrained('alert_recipient_groups', 'id', 'alert_group_sites_group_fk')->cascadeOnDelete();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->primary(['alert_recipient_group_id', 'site_id'], 'alert_recipient_group_sites_primary');
        });
        Schema::table('alert_deliveries', function (Blueprint $table): void {
            $table->string('delivery_key', 64)->nullable()->unique();
            $table->string('audience', 20)->nullable();
        });
        DB::table('alert_deliveries')->where('state', 'pending')->update([
            'state' => 'cancelled', 'lease' => null, 'leased_until' => null, 'next_attempt_at' => null,
            'error' => 'Alert preferences were replaced; configure recipients to resume alerts.',
        ]);
        DB::table('customer_alert_subscriptions')->delete();
        DB::table('alert_subscriptions')->delete();
    }

    /**
     * Remove explicit recipient groups; discarded personal preferences cannot be restored.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('alert_deliveries', function (Blueprint $table): void {
            $table->dropUnique(['delivery_key']);
            $table->dropColumn(['delivery_key', 'audience']);
        });
        Schema::dropIfExists('alert_recipient_group_sites');
        Schema::dropIfExists('alert_recipient_groups');
    }
};
