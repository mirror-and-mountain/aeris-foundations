@php
    $backupStorage = app(\MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage::class);
    $backupLocations = $backupStorage->availableLocations();
    $selectedBackupLocation = $selectedBackupLocation ?? null;
    if ($selectedBackupLocation === null) {
        try {
            $selectedBackupLocation = $backupStorage->defaultLocation();
        } catch (\RuntimeException $exception) {
            $selectedBackupLocation = '';
        }
    }
    $selectedBackupLocation = old('backup_location', $selectedBackupLocation);
@endphp
<label for="backup_location">@copy('forms.sites.backup-location.label')</label>
<select id="backup_location" name="backup_location" required>
    @if (! is_string($selectedBackupLocation) || ! isset($backupLocations[$selectedBackupLocation]))
        <option value="" selected disabled>@copy('forms.sites.backup-location.unavailable')</option>
    @endif
    @foreach ($backupLocations as $handle => $label)
        <option value="{{ $handle }}" @selected($selectedBackupLocation === $handle)>{{ $label }}</option>
    @endforeach
</select>
<p class="muted">@copy('forms.sites.backup-location.help')</p>
