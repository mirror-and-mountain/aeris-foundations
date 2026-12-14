<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track whether revised request terms need the customer's approval.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->boolean('terms_approval_required')->default(false);
            $table->foreignId('terms_approved_by')->nullable()->constrained('portal_users')->nullOnDelete();
            $table->timestamp('terms_approved_at')->nullable();
            $table->char('approved_terms_token', 64)->nullable();
        });
        DB::table('portal_site_requests')
            ->where('status', 'pending')->whereNull('site_id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('portal_purchases')
                    ->whereColumn('portal_purchases.portal_site_request_id', 'portal_site_requests.id');
            })->update(['terms_approval_required' => true]);
    }

    /**
     * Remove the request terms approval flag.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('terms_approved_by');
            $table->dropColumn(['terms_approval_required', 'terms_approved_at', 'approved_terms_token']);
        });
    }
};
