@php
    $previousZone = old('action') === 'test' ? old('zone_id') : null;
    $newZone = is_string($previousZone) && ! isset($hostingZones[strtolower($previousZone)]) ? $previousZone : '';
@endphp
<section class="card cloudflare-settings-card" x-data="{adding: @js($hostingZones === [] || $newZone !== '')}">
    <div class="card-header">
        <h2>@copy('pages.integrations.cloudflare.text-domains-and-tunnels') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.domains', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.text-domains-and-tunnels')])</h2>
        <button type="button" class="button-secondary" x-cloak x-show="!adding" x-on:click="adding=true; $nextTick(() => $refs.zoneId.focus())" @disabled(! $connected)>@copy('pages.integrations.cloudflare.hosting-zones.add')</button>
    </div>
    <p class="muted">@copy('pages.integrations.cloudflare.hosting-zones.help')</p>
    @if ($connected)
        @foreach ($hostingZones as $id => $zone)
            <form id="hosting-zone-{{ $loop->index }}" method="post" action="{{ route('integrations.cloudflare.zones.update') }}">@csrf</form>
            <form id="hosting-zone-{{ $loop->index }}-active" method="post" action="{{ route('integrations.cloudflare.zones.update') }}">
                @csrf
                <input type="hidden" name="zone_id" value="{{ $id }}">
                <input type="hidden" name="action" value="{{ $zone['active'] ? 'deactivate' : 'activate' }}">
            </form>
        @endforeach
        <form id="hosting-zone-new" method="post" action="{{ route('integrations.cloudflare.zones.update') }}">@csrf</form>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr>
                    <th scope="col">@copy('pages.integrations.cloudflare.label-zone-id')</th>
                    <th scope="col">@copy('pages.integrations.cloudflare.hosting-zones.domain')</th>
                    <th scope="col">@copy('pages.integrations.cloudflare.hosting-zones.token')</th>
                    <th scope="col">@copy('pages.integrations.cloudflare.hosting-zones.status')</th>
                    <th scope="col">@copy('pages.integrations.cloudflare.hosting-zones.active')</th>
                    <th scope="col">@copy('pages.integrations.cloudflare.hosting-zones.actions')</th>
                </tr></thead>
                <tbody>
                    @foreach ($hostingZones as $id => $zone)
                        @php($form = 'hosting-zone-'.$loop->index)
                        @php($stored = filled($integration->credentials['zone_tokens'][$id] ?? null))
                        <tr>
                            <td><input form="{{ $form }}" name="zone_id" value="{{ $id }}" aria-label="@copy('pages.integrations.cloudflare.label-zone-id')" readonly></td>
                            <td><input value="{{ $zone['name'] }}" aria-label="@copy('pages.integrations.cloudflare.hosting-zones.domain')" readonly></td>
                            <td>
                                <input form="{{ $form }}" name="zone_token" type="password" maxlength="4096" autocomplete="new-password" aria-label="@copy('pages.integrations.cloudflare.hosting-zones.token')" placeholder="@copy($stored ? 'pages.integrations.cloudflare.token-stored' : 'pages.integrations.cloudflare.hosting-zones.main-token')">
                                @if ($stored)
                                    <label class="checkbox-label"><input form="{{ $form }}" type="checkbox" name="use_main_token" value="1"> @copy('pages.integrations.cloudflare.hosting-zones.use-main-token')</label>
                                @endif
                            </td>
                            <td>@copy(($zone['dns_verified'] ?? false) ? 'pages.integrations.cloudflare.hosting-zones.verified' : 'pages.integrations.cloudflare.hosting-zones.untested')</td>
                            <td>
                                <input form="{{ $form }}-active" type="checkbox" aria-label="@copy('pages.integrations.cloudflare.hosting-zones.active-label', ['domain' => $zone['name']])" @checked($zone['active']) @disabled(! $zone['active'] && ! ($zone['dns_verified'] ?? false)) x-on:change="$el.form.requestSubmit()">
                            </td>
                            <td x-data="{busy:false}">
                                <div class="flex items-center gap-2">
                                <button form="{{ $form }}" type="submit" class="button-secondary" name="action" value="test">@copy('pages.integrations.cloudflare.hosting-zones.test')</button>
                                @if (in_array($id, $hostingZonesInUse ?? [], true))
                                    <span title="@copy('pages.integrations.cloudflare.hosting-zones.in-use')">
                                        <button type="button" class="button-secondary worker-assignment-remove" disabled aria-label="@copy('pages.integrations.cloudflare.hosting-zones.remove-label', ['domain' => $zone['name']])" aria-description="@copy('pages.integrations.cloudflare.hosting-zones.in-use')">×</button>
                                    </span>
                                @else
                                    <button type="button" class="button-secondary worker-assignment-remove" aria-label="@copy('pages.integrations.cloudflare.hosting-zones.remove-label', ['domain' => $zone['name']])" x-on:click="$refs.removeZone.showModal()">×</button>
                                    <x-aeris::modal class="dialog-sm" x-ref="removeZone" aria-labelledby="remove-zone-heading-{{ $loop->index }}" x-on:cancel="if(busy) $event.preventDefault()">
                                        <div class="dialog-header">
                                            <h3 id="remove-zone-heading-{{ $loop->index }}">@copy('pages.integrations.cloudflare.hosting-zones.remove')</h3>
                                            <button type="button" class="dialog-close" aria-label="@copy('pages.shared.notices.close')" x-on:click="$refs.removeZone.close()" :disabled="busy">×</button>
                                        </div>
                                        <p>@copy('pages.integrations.cloudflare.hosting-zones.confirm-remove', ['domain' => $zone['name']])</p>
                                        <form method="post" action="{{ route('integrations.cloudflare.zones.update') }}" x-on:submit="if(busy) $event.preventDefault(); else busy = true">
                                            @csrf
                                            <input type="hidden" name="zone_id" value="{{ $id }}">
                                            <div class="dialog-actions">
                                                <button type="button" class="button-secondary" x-on:click="$refs.removeZone.close()" :disabled="busy" autofocus>@copy('pages.shared.notices.close')</button>
                                                <button type="submit" class="button-danger" name="action" value="remove" :disabled="busy">@copy('pages.integrations.cloudflare.hosting-zones.remove')</button>
                                            </div>
                                        </form>
                                    </x-aeris::modal>
                                @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    <tr x-show="adding">
                        <td><input form="hosting-zone-new" name="zone_id" value="{{ $newZone }}" maxlength="32" required x-ref="zoneId" aria-label="@copy('pages.integrations.cloudflare.label-zone-id')"></td>
                        <td>—</td>
                        <td><input form="hosting-zone-new" name="zone_token" type="password" maxlength="4096" autocomplete="new-password" aria-label="@copy('pages.integrations.cloudflare.hosting-zones.token')" placeholder="@copy('pages.integrations.cloudflare.hosting-zones.main-token')"></td>
                        <td>@copy('pages.integrations.cloudflare.hosting-zones.untested')</td>
                        <td>—</td>
                        <td><button form="hosting-zone-new" type="submit" class="button-secondary" name="action" value="test">@copy('pages.integrations.cloudflare.hosting-zones.test')</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <form method="post" action="{{ route('integrations.cloudflare.zones.update') }}">
            @csrf
            <label for="default-hosting-zone">@copy('pages.integrations.cloudflare.hosting-zones.default')</label>
            <select id="default-hosting-zone" name="zone_id" required>
                <option value="">@copy('pages.integrations.cloudflare.hosting-zones.choose')</option>
                @foreach ($hostingZones as $id => $zone)
                    @if ($zone['active'] && $zone['verified'])
                        <option value="{{ $id }}" @selected($id === $defaultHostingZone)>{{ $zone['name'] }}</option>
                    @endif
                @endforeach
            </select>
            <button type="submit" name="action" value="default">@copy('pages.integrations.cloudflare.hosting-zones.save-default')</button>
        </form>
    @endif
</section>
