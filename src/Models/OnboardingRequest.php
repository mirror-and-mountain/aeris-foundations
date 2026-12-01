<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnboardingRequest extends Model
{
    protected $fillable = ['key_hash', 'payload_hash', 'organization_id', 'invitation_id', 'state'];

    protected $hidden = ['key_hash', 'payload_hash'];

    /**
     * Get the original invitation, if it has not been deleted.
     *
     * @return BelongsTo<OrganizationInvitation, $this>
     */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(OrganizationInvitation::class);
    }
}
