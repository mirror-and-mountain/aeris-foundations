<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Mail\OrganizationInvitationMail;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\OrganizationInvitation;
use MM\Aeris\Models\User;
use MM\Aeris\Support\Copy;

class SendOrganizationInvitation
{
    /**
     * Create the service with its dependencies.
     *
     * @param  OrganizationAccess  $access
     * @return void
     */
    public function __construct(private OrganizationAccess $access) {}

    /**
     * Deliver a single-use invitation and retain only its token hash.
     *
     * @param  Organization  $organization
     * @param  string  $email
     * @param  string  $role
     * @param  User|null  $actor
     * @return void
     */
    public function send(Organization $organization, string $email, string $role, ?User $actor = null): void
    {
        if (! in_array(config('mail.mailers.'.config('mail.default').'.transport'), ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
            throw ValidationException::withMessages(['email' => Copy::text('messages.send-organization-invitation.configure-a-non-logging-mail-delivery-transport-d297c04')]);
        }

        $token = bin2hex(random_bytes(32));
        DB::transaction(function () use ($email, $role, $organization, $token, $actor): void {
            $organization = $this->access->lockForManagement($organization->id, $actor);
            abort_if($actor !== null && $organization->pivot->role !== OrganizationRole::Owner, 403);
            OrganizationInvitation::create([
                'organization_id' => $organization->id,
                'email' => strtolower($email),
                'role' => $role,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours(48),
            ]);
            Mail::to($email)->send(new OrganizationInvitationMail(
                $organization->name,
                route('user.invitations.accept').'#'.$token,
            ));
        });
    }
}
