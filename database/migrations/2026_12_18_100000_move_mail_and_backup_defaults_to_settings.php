<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Move mail sender and default backup location choices from Cloudflare into portal settings.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            foreach (['operator', 'customer'] as $audience) {
                $table->string($audience.'_mailer', 64)->nullable();
                $table->string($audience.'_mail_from', 254)->nullable();
                $table->string($audience.'_mail_from_name', 120)->nullable();
            }
            $table->string('default_backup_location', 80)->nullable();
        });
        $row = DB::table('integrations')->where('provider', 'cloudflare')->first();
        if ($row === null) {
            return;
        }
        $settings = json_decode((string) $row->settings, true) ?: [];
        $values = [];
        foreach (['operator' => ['email_enabled', 'email_from'], 'customer' => ['customer_email_enabled', 'customer_email_from']] as $audience => [$enabled, $from]) {
            if (($settings[$enabled] ?? false) === true) {
                $values[$audience.'_mailer'] = 'cloudflare';
                $settings['email_available'] = true;
            }
            if (is_string($settings[$from] ?? null) && $settings[$from] !== '') {
                $values[$audience.'_mail_from'] = $settings[$from];
            }
        }
        $selection = $settings['backup_storage'] ?? 'aeris';
        if ($selection === 'r2') {
            $selection = is_string($settings['r2_profile_id'] ?? null) ? 'aeris-r2:'.$settings['r2_profile_id'] : 'aeris';
        }
        if (is_string($selection) && preg_match('/\A(?:aeris|aeris-r2:[a-f0-9]{64})\z/', $selection)) {
            DB::table('sites')->whereNull('backup_location')->update(['backup_location' => $selection]);
            if ($selection !== 'aeris') {
                $values['default_backup_location'] = $selection;
            }
        }
        if ($values !== []) {
            if (DB::table('portal_settings')->where('id', 1)->exists()) {
                DB::table('portal_settings')->where('id', 1)->update($values);
            } else {
                DB::table('portal_settings')->insert(['id' => 1, 'portal_name' => config('aeris.name', 'Aeris'),
                    'created_at' => now(), 'updated_at' => now()] + $values);
            }
        }
        unset($settings['email_enabled'], $settings['email_from'], $settings['customer_email_enabled'],
            $settings['customer_email_from'], $settings['backup_storage']);
        $enabled = (bool) ($settings['domains_enabled'] ?? $row->enabled) || (bool) ($settings['storage_enabled'] ?? false);
        DB::table('integrations')->where('id', $row->id)->update(['settings' => json_encode($settings), 'enabled' => $enabled]);
    }

    /**
     * Restore the Cloudflare-held selections and remove the portal settings columns.
     *
     * @return void
     */
    public function down(): void
    {
        $portal = DB::table('portal_settings')->where('id', 1)->first();
        $row = DB::table('integrations')->where('provider', 'cloudflare')->first();
        if ($row !== null && $portal !== null) {
            $settings = json_decode((string) $row->settings, true) ?: [];
            $settings['email_enabled'] = $portal->operator_mailer === 'cloudflare';
            $settings['email_from'] = $portal->operator_mail_from;
            $settings['customer_email_enabled'] = $portal->customer_mailer === 'cloudflare';
            $settings['customer_email_from'] = $portal->customer_mail_from;
            $settings['backup_storage'] = $portal->default_backup_location ?? 'aeris';
            unset($settings['email_available'], $settings['email_checked_at']);
            DB::table('integrations')->where('id', $row->id)->update(['settings' => json_encode($settings),
                'enabled' => $row->enabled || $settings['email_enabled'] || $settings['customer_email_enabled']]);
        }
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->dropColumn(['operator_mailer', 'operator_mail_from', 'operator_mail_from_name',
                'customer_mailer', 'customer_mail_from', 'customer_mail_from_name', 'default_backup_location']);
        });
    }
};
