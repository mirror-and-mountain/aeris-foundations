<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;

class PortalSetting extends Model
{
    public const PALETTES = [
        'forest' => 'Forest',
        'ocean' => 'Ocean',
        'plum' => 'Plum',
        'slate' => 'Slate',
    ];

    protected $fillable = ['portal_name', 'palette', 'logo_path', 'organizations_enabled', 'users_enabled', 'local_site_creation_enabled', 'base_domain'];

    /**
     * Cast feature settings to their native types.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['organizations_enabled' => 'boolean', 'users_enabled' => 'boolean', 'local_site_creation_enabled' => 'boolean'];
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
     * Resolve the portal-wide user access setting.
     *
     * @return bool
     */
    public function usersEnabled(): bool
    {
        return $this->organizationsEnabled() && ($this->users_enabled ?? config('aeris.users_enabled'));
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
     * Resolve the saved base domain or the configured default.
     *
     * @return string|null
     */
    public function baseDomain(): ?string
    {
        return $this->base_domain ?? config('aeris.base_domain');
    }

    /**
     * Return the saved branding or the default branding before it is saved.
     *
     * @return self
     */
    public static function current(): self
    {
        return static::query()->find(1) ?? new static([
            'portal_name' => config('aeris.name', 'Aeris'),
            'palette' => 'forest',
        ]);
    }
}
