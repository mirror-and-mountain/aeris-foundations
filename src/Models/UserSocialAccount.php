<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Support\Models;

class UserSocialAccount extends Model
{
    protected $table = 'user_social_accounts';

    protected $fillable = ['user_id', 'provider', 'provider_id'];

    /**
     * Get the user owning this linked identity.
     *
     * @return BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(Models::user());
    }
}
