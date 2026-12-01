<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;

class Integration extends Model
{
    protected $fillable = ['provider', 'enabled', 'credentials', 'settings'];

    protected $hidden = ['credentials'];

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
