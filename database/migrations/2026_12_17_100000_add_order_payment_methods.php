<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record each order's payment method and replace the request/purchase plan mode.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->string('payment_method', 20)->default('subscription');
        });
        DB::table('portal_site_requests')->whereNotIn('id', DB::table('portal_purchases')->select('portal_site_request_id'))
            ->update(['payment_method' => 'invoice']);
        DB::table('portal_site_requests')->where('status', 'pending')->whereNull('site_id')
            ->whereNotIn('id', DB::table('portal_purchases')->select('portal_site_request_id'))
            ->update(['status' => 'cancelled', 'review_note' => 'Manual site requests were replaced by orders.']);
        foreach (DB::table('feature_configurations')->where('feature', 'aeris.customer-portals')->get() as $row) {
            $settings = $this->settings($row->settings);
            $mode = $settings['plan_mode'] ?? 'request';
            unset($settings['plan_mode']);
            $settings['allow_pay_by_subscription'] ??= $mode === 'purchase';
            $settings['allow_pay_by_invoice'] ??= $mode !== 'purchase';
            DB::table('feature_configurations')->where('id', $row->id)->update(['settings' => Crypt::encryptString(json_encode($settings))]);
        }
    }

    /**
     * Remove payment methods and restore the closest plan mode.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (DB::table('feature_configurations')->where('feature', 'aeris.customer-portals')->get() as $row) {
            $settings = $this->settings($row->settings);
            $settings['plan_mode'] = ($settings['allow_pay_by_subscription'] ?? true) ? 'purchase' : 'request';
            unset($settings['allow_pay_by_subscription'], $settings['allow_pay_by_invoice']);
            DB::table('feature_configurations')->where('id', $row->id)->update(['settings' => Crypt::encryptString(json_encode($settings))]);
        }
        Schema::table('portal_site_requests', function (Blueprint $table): void {
            $table->dropColumn('payment_method');
        });
    }

    /**
     * Decode encrypted feature settings the same way as the model's encrypted array cast.
     *
     * @param  string|null  $value  Stored settings payload.
     * @return array<string, mixed>
     */
    private function settings(?string $value): array
    {
        return $value === null ? [] : (json_decode(Crypt::decryptString($value), true) ?: []);
    }
};
