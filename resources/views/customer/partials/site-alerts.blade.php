@if (\MM\Aeris\Alerts\AlertType::organizationEnvironments() !== [])
@include('aeris::alerts.preferences', [
    'alertId' => 'site-alerts',
    'alertAction' => route('customer.sites.alerts.update', [$organization->id, $site->id]),
    'alertTitle' => \MM\Aeris\Support\Copy::text('pages.alerts.site-title'),
    'alertDescription' => \MM\Aeris\Support\Copy::text($membership->role === 'owner' ? 'pages.alerts.site-owner-description' : 'pages.alerts.site-admin-description'),
    'alertRequiredNote' => $membership->role === 'owner' ? \MM\Aeris\Support\Copy::text('pages.alerts.site-organization-note') : null,
    'alertRecipients' => $siteAlertRecipients,
    'alertSelection' => $siteAlertEvents,
    'alertOptional' => \MM\Aeris\Alerts\AlertType::organizationEnvironments(),
])
@endif
