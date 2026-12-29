<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Remove the demo site feature and organisation-scoped API credentials and webhooks.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::dropIfExists('demo_requests');
        Schema::dropIfExists('demo_credentials');
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('demo_source_site_id');
            $table->dropColumn(['demo_site_enabled', 'demo_lifetime_seconds', 'demo_reset_tables']);
        });

        DB::table('api_tokens')->whereNotNull('organization_id')->delete();
        foreach (DB::table('api_tokens')->get(['id', 'abilities']) as $token) {
            $abilities = array_values(array_filter(json_decode($token->abilities, true) ?: [],
                fn ($ability) => in_array($ability, ['organizations:read', 'organizations:write', 'users:read', 'users:write'], true)));
            $abilities === []
                ? DB::table('api_tokens')->where('id', $token->id)->delete()
                : DB::table('api_tokens')->where('id', $token->id)->update(['abilities' => json_encode($abilities)]);
        }
        Schema::table('api_tokens', fn (Blueprint $table) => $table->dropConstrainedForeignId('organization_id'));

        DB::table('webhook_events')->delete();
        DB::table('webhook_endpoints')->whereNotNull('organization_id')->delete();
        DB::table('webhook_endpoints')->update(['events' => json_encode([]), 'enabled' => false]);
        Schema::table('webhook_events', fn (Blueprint $table) => $table->dropConstrainedForeignId('organization_id'));
        Schema::table('webhook_endpoints', fn (Blueprint $table) => $table->dropConstrainedForeignId('organization_id'));
    }

    /**
     * Restore the removed columns empty; deleted demo data and organisation credentials are not recoverable.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (['api_tokens', 'webhook_endpoints', 'webhook_events'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete());
        }
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->boolean('demo_site_enabled')->default(false);
            $table->foreignUlid('demo_source_site_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->unsignedBigInteger('demo_lifetime_seconds')->default(3600);
            $table->json('demo_reset_tables')->nullable();
        });
    }
};
