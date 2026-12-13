<?php

namespace MM\Aeris\Integrations\Models;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use MM\Aeris\Features\Features;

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
        $connected = (app(Features::class)->integration($this->provider)->connected)($this);
        if (! is_bool($connected)) {
            throw new InvalidArgumentException('Aeris integration connection predicates must return a boolean.');
        }

        return $connected;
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
