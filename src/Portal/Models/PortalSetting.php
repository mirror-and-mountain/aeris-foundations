<?php

namespace MM\Aeris\Portal\Models;

use Illuminate\Database\Eloquent\Model;
use MM\Aeris\Sites\Models\Site;

class PortalSetting extends Model
{
    protected $fillable = ['portal_name', 'logo_path', 'support_email', 'support_url', 'organizations_enabled', 'local_site_creation_enabled', 'base_domain', 'log_retention_days', 'environment_sizes', 'demo_site_enabled', 'demo_source_site_id', 'demo_lifetime_seconds', 'demo_reset_tables',
        'operator_mailer', 'operator_mail_from', 'operator_mail_from_name', 'customer_mailer', 'customer_mail_from', 'customer_mail_from_name', 'default_backup_location'];

    /**
     * Cast feature settings to their native types.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['organizations_enabled' => 'boolean', 'local_site_creation_enabled' => 'boolean', 'customer_portals_enabled' => 'boolean', 'setup_completed_at' => 'datetime', 'backup_policies' => 'array', 'log_retention_days' => 'integer', 'environment_sizes' => 'array',
            'demo_site_enabled' => 'boolean', 'demo_source_site_id' => 'integer', 'demo_lifetime_seconds' => 'integer', 'demo_reset_tables' => 'array'];
    }

    /**
     * Resolve the portal override or the operator's configured default.
     *
     * @return bool
     */
    public function organizationsEnabled(): bool
    {
        return $this->organizations_enabled ?? config('aeris.organizations_enabled');
    }

    /**
     * Resolve whether the portal may create sites outside organizations.
     *
     * @return bool Whether local creation is enabled.
     */
    public function localSiteCreationEnabled(): bool
    {
        return $this->local_site_creation_enabled ?? config('aeris.local_site_creation_enabled');
    }

    /**
     * Keep existing local sites accessible when new local creation is disabled.
     *
     * @return bool Whether local-site navigation is useful.
     */
    public function localSitesVisible(): bool
    {
        return $this->localSiteCreationEnabled() || Site::whereNull('organization_id')->exists();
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
