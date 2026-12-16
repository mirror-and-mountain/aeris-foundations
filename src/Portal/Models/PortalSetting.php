<?php

namespace MM\Aeris\Portal\Models;

use Illuminate\Database\Eloquent\Model;

class PortalSetting extends Model
{
    protected $fillable = ['portal_name', 'logo_path', 'support_email', 'support_url', 'base_domain', 'log_retention_days', 'environment_sizes', 'wordpress_hosting_enabled', 'worker_pools_enabled', 'demo_site_enabled', 'demo_source_site_id', 'demo_lifetime_seconds', 'demo_reset_tables',
        'operator_mailer', 'operator_mail_from', 'operator_mail_from_name', 'customer_mailer', 'customer_mail_from', 'customer_mail_from_name', 'default_backup_location'];

    /**
     * Cast feature settings to their native types.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['management_require_mfa' => 'boolean', 'customer_portals_enabled' => 'boolean', 'wordpress_hosting_enabled' => 'boolean', 'worker_pools_enabled' => 'boolean', 'setup_completed_at' => 'datetime', 'backup_policies' => 'array', 'log_retention_days' => 'integer', 'environment_sizes' => 'array',
            'demo_site_enabled' => 'boolean', 'demo_source_site_id' => 'string', 'demo_lifetime_seconds' => 'integer', 'demo_reset_tables' => 'array'];
    }

    /**
     * Whether management users must enrol in two-factor authentication; off until an operator turns it on.
     *
     * @return bool
     */
    public static function managementMfaRequired(): bool
    {
        return (bool) (static::query()->whereKey(1)->value('management_require_mfa') ?? false);
    }

    /**
     * Return the saved branding or the default branding before it is saved.
     *
     * @return PortalSetting
     */
    public static function current(): self
    {
        return static::query()->find(1) ?? new static([
            'portal_name' => config('aeris.name', 'Aeris'),
        ]);
    }
}
