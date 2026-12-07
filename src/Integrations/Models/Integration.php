<?php

namespace MM\Aeris\Integrations\Models;

use Illuminate\Database\Eloquent\Model;

class Integration extends Model
{
    protected $fillable = ['provider', 'enabled', 'credentials', 'settings'];

    protected $hidden = ['credentials'];

    /**
     * Recognize an explicit connection and retain previously configured accounts.
     *
     * @return bool Whether account credentials are connected.
     */
    public function connected(): bool
    {
        $settings = $this->settings ?? [];
        if (array_key_exists('connected', $settings)) {
            return $settings['connected'] === true;
        }

        return is_string($settings['account_id'] ?? null)
            && preg_match('/\A[a-f0-9]{32}\z/i', $settings['account_id']) === 1
            && filled($this->credentials['token'] ?? null);
    }

    /**
     * Encrypt provider credentials independently of displayable settings.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'credentials' => 'encrypted:array', 'settings' => 'array'];
    }
}
