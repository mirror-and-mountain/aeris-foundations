@php
    $zones = app(\MM\Aeris\Integrations\Cloudflare\Services\CloudflareZones::class);
    $zoneOptions = $zones->options();
@endphp
@if ($zoneOptions !== [])
    <label for="cloudflare-zone-id">@copy('pages.integrations.cloudflare.hosting-zones.site-label')</label>
    <select id="cloudflare-zone-id" name="cloudflare_zone_id" required>
        <option value="">@copy('pages.integrations.cloudflare.hosting-zones.choose')</option>
        @foreach ($zoneOptions as $id => $domain)
            <option value="{{ $id }}" @selected(old('cloudflare_zone_id', $zones->defaultId()) === $id)>{{ $domain }}</option>
        @endforeach
    </select>
@endif
