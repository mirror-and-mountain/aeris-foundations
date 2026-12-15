<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add organisation billing contacts and move customer alert selections onto individual sites.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->string('billing_name', 100)->nullable();
            $table->string('billing_email', 254)->nullable();
            $table->string('billing_address_line1', 200)->nullable();
            $table->string('billing_address_line2', 200)->nullable();
            $table->string('billing_city', 100)->nullable();
            $table->string('billing_postal_code', 20)->nullable();
            $table->string('billing_state', 100)->nullable();
            $table->char('billing_country', 2)->nullable();
            $table->timestamp('billing_contact_updated_at')->nullable();
            $table->timestamp('billing_contact_synced_at')->nullable();
        });

        DB::transaction(function (): void {
            $groups = DB::table('alert_recipient_groups')->where('audience', 'customer')
                ->where(fn ($query) => $query->where('scope', 'like', 'customer:%')->orWhere('scope', 'like', 'customer-member:%'))->get();
            foreach ($groups as $group) {
                $siteIds = DB::table('alert_recipient_group_sites')->where('alert_recipient_group_id', $group->id)->pluck('site_id');
                foreach ($siteIds as $siteId) {
                    $scope = $group->portal_membership_id === null
                        ? 'customer-site:'.$siteId : 'customer-site-member:'.$group->portal_membership_id.':'.$siteId;
                    $id = DB::table('alert_recipient_groups')->insertGetId([
                        'scope' => $scope, 'organization_id' => $group->organization_id,
                        'portal_membership_id' => $group->portal_membership_id, 'audience' => 'customer',
                        'recipients' => $group->recipients, 'events' => $group->events,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('alert_recipient_group_sites')->insert(['alert_recipient_group_id' => $id, 'site_id' => $siteId]);
                }
                DB::table('alert_recipient_groups')->where('id', $group->id)->delete();
            }
        });
    }

    /**
     * Remove billing contact columns; per-site alert selections remain valid per-site groups.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropColumn([
                'billing_name', 'billing_email', 'billing_address_line1', 'billing_address_line2', 'billing_city',
                'billing_postal_code', 'billing_state', 'billing_country', 'billing_contact_updated_at', 'billing_contact_synced_at',
            ]);
        });
    }
};
