@copy('mail.organization-invitation.you-have-been-invited-to-join-value1', ['value1' => $organizationName])

@copy('mail.organization-invitation.open-this-link-to-accept-the-invitation')
{{ $invitationUrl }}

@copy('mail.organization-invitation.the-invitation-expires-in-48-hours-and')
