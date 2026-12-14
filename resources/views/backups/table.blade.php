@php
    $organizationsEnabled = \MM\Aeris\Portal\Models\PortalSetting::current()->organizationsEnabled();
@endphp
<div data-backup-table="{{ $tableId }}" x-data="{
    search: '', environment: '', state: '', timer: null, checking: false, unavailable: false,
    matches(row) {
        return row.search.includes(this.search.trim().toLowerCase())
            &amp;&amp; (!this.environment || row.environment === this.environment)
            &amp;&amp; (!this.state || row.state === this.state)
    },
    async refresh() {
        if (document.hidden || this.checking || this.$el.querySelector('dialog[open]') || this.$el.contains(document.activeElement)) return
        this.checking = true
        try {
            const response = await fetch(window.location.href, { headers: { 'Accept': 'text/html' }, cache: 'no-store' })
            if (!response.ok || response.redirected) throw new Error('Backup list request failed: ' + response.status)
            const page = new DOMParser().parseFromString(await response.text(), 'text/html')
            const latest = page.querySelector(`[data-backup-table='${this.$el.dataset.backupTable}'] tbody`)
            if (!latest) throw new Error('Backup list is unavailable')
            this.$el.querySelector('tbody').replaceChildren(...Array.from(latest.childNodes, node => document.importNode(node, true)))
            this.unavailable = false
            window.aerisNotify({source: 'backup-refresh', type: 'clear'})
            window.aerisRefreshNotices(page)
        } catch (error) {
            console.error('Automatic backup refresh failed.', error)
            this.unavailable = true
            window.aerisNotify({source: 'backup-refresh', type: 'error', message: @js(\MM\Aeris\Support\Copy::text('pages.shared.notices.refresh-unavailable'))})
        } finally { this.checking = false }
    },
    init() { @if ($backups->contains(fn ($backup) => in_array($backup->state, ['queued', 'running', 'transferring'], true))) this.timer = setInterval(() => this.refresh(), 10000) @endif },
    destroy() { clearInterval(this.timer) }
}">
    @if ($localFilters)
        <div class="filter-bar" x-cloak>
            @include('aeris::backups.filters')
        </div>
    @endif
    <div class="table-scroll">
        <table class="data-table">
            <thead><tr><th scope="col">@copy('pages.backups.table.th-site')</th><th scope="col">@copy('pages.backups.table.th-environment')</th><th scope="col">@copy('pages.backups.table.th-organization')</th><th scope="col">@copy('pages.backups.table.th-status')</th><th scope="col">@copy('pages.backups.table.th-size')</th><th scope="col">@copy('pages.backups.table.th-location')</th><th scope="col">@copy('pages.backups.table.th-created')</th><th scope="col">@copy('pages.backups.table.th-actions')</th></tr></thead>
            <tbody>
            @forelse ($backups as $backup)
                @php
                    $environmentLabel = \MM\Aeris\Support\Copy::text('pages.backups.filters.environments.'.$backup->environment);
                    $siteUrl = $backup->site && $backup->site->organization_id === $backup->organization_id
                        && ($backup->organization_id === null || $organizationsEnabled)
                        ? ($backup->organization_id === null
                            ? route('sites.show', $backup->site_id)
                            : route(($customerTable ?? false) ? 'customer.sites.show' : 'organizations.sites.show', [$backup->organization_id, $backup->site_id]))
                        : null;
                @endphp
                <tr data-backup-row data-search="{{ mb_strtolower($backup->site_slug.' '.$backup->environment.' '.($backup->organization?->name ?? \MM\Aeris\Support\Copy::text('pages.backups.table.text-local-site'))) }}" data-environment="{{ $backup->environment }}" data-state="{{ $backup->state }}" x-show="matches($el.dataset)">
                    <td>@if ($siteUrl)<a href="{{ $siteUrl }}">{{ $backup->site_slug }}</a>@else{{ $backup->site_slug }}@endif @if (! $backup->site_id)<span class="site-meta">@copy('pages.backups.table.span-site-removed')</span>@endif</td>
                    <td>@if ($siteUrl && $backup->site_environment_id)<a href="{{ $siteUrl }}#environment-{{ $backup->site_environment_id }}">{{ $environmentLabel }}</a>@else{{ $environmentLabel }}@endif @if (! $backup->site_environment_id)<span class="site-meta">@copy('pages.backups.table.span-environment-removed')</span>@endif <span class="site-meta">{{ \MM\Aeris\Support\Copy::text('pages.settings.backups.'.(in_array($backup->provenance, ['scheduled', 'sync', 'recovery', 'runtime'], true) ? $backup->provenance : 'manual')) }}</span></td>
                    <td>@if ($backup->organization && $organizationsEnabled)<a href="{{ route(($customerTable ?? false) ? 'customer.organizations.show' : 'organizations.show', $backup->organization_id) }}">{{ $backup->organization->name }}</a>@else{{ $backup->organization?->name ?? \MM\Aeris\Support\Copy::text('pages.backups.table.text-local-site') }}@endif</td>
                    <td>
                        <span class="status status-{{ $backup->state }}">{{ match ($backup->state) {
                            'queued' => \MM\Aeris\Support\Copy::text('pages.backups.table.text-waiting'), 'running' => \MM\Aeris\Support\Copy::text('pages.backups.table.text-creating'), 'transferring' => \MM\Aeris\Support\Copy::text('pages.backups.table.text-saving'),
                            'ready' => \MM\Aeris\Support\Copy::text('pages.backups.table.text-complete'), 'unknown' => \MM\Aeris\Support\Copy::text('pages.backups.table.text-needs-attention'), 'failed' => \MM\Aeris\Support\Copy::text('pages.backups.filters.states.failed'), default => ucfirst($backup->state),
                        } }}</span>
                        @if (! $backup->error && $backup->phase && in_array($backup->state, ['queued', 'running', 'transferring'], true))
                            <span class="site-meta">{{ ucfirst(str_replace('_', ' ', $backup->phase)) }}</span>
                        @endif
                        @if ($backup->worker_cleanup_pending)<span class="site-meta">@copy('pages.backups.table.span-worker-copy-requires-cleanup')</span>@endif
                    </td>
                    <td>{{ $backup->size === null ? '—' : \MM\Aeris\Support\Copy::text('pages.backups.table.bytes', ['size' => number_format($backup->size)]) }}</td>
                    <td>{{ app(\MM\Aeris\Backups\Services\SiteBackups::class)->storageLocation($backup) }}</td>
                    <td>{{ $backup->created_at?->format('Y-m-d H:i T') }}</td>
                    <td>
                        @if (! empty($cancelTransferRoute) && $backup->site && in_array($backup->state, ['queued', 'running', 'transferring'], true) && ! $backup->transfer_cancel_requested_at)
                            @include('aeris::backups.cancel-transfer', ['cancelTransferParameters' => $deleteParameters, 'cancelBackupId' => $backup->id, 'cancelSiteSlug' => $backup->site->slug])
                        @endif
                        @if ($canDeleteBackups && in_array($backup->state, ['ready', 'failed'], true))
                            <div class="action-bar" x-data="{ deleting: false, restoring: false }">
                                @if ($backup->state === 'ready' && $siteUrl)
                                    @if (! empty($restoreRoute) && $restoreEnvironments->isNotEmpty())
                                        <button class="icon-action" type="button" x-cloak x-on:click="$refs.confirmRestore.showModal()" title="{{ \MM\Aeris\Support\Copy::text('pages.backups.table.title') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.backups.table.restore-label', ['site' => $backup->site_slug, 'environment' => $backup->environment]) }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-restore"></use></svg></button>
                                        <x-aeris::modal class="dialog-sm" x-ref="confirmRestore" aria-labelledby="restore-backup-heading-{{ $backup->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmRestore.close()">
                                            <div class="dialog-header">
                                                <h3 id="restore-backup-heading-{{ $backup->id }}">@copy('pages.backups.table.h3-restore-backup')</h3>
                                                <button type="button" class="dialog-close" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.backups.table.aria-label-close') }}" x-on:click="$refs.confirmRestore.close()">×</button>
                                            </div>
                                            <p>@copy('pages.backups.table.restore-warning', ['environment' => $environmentLabel, 'date' => $backup->created_at?->format('Y-m-d H:i T')])</p>
                                            <form method="post" action="{{ route($restoreRoute, $deleteParameters + ['backup' => $backup->id]) }}" x-on:submit="if (restoring) $event.preventDefault(); else restoring = true">
                                                @csrf
                                                <input type="hidden" name="confirmation" value="overwrite">
                                                <label>@copy('pages.backups.table.label-destination')<select name="destination" required>
                                                    @foreach ($restoreEnvironments as $target)
                                                        <option value="{{ $target->name }}" @selected($target->name === $backup->environment)>{{ \MM\Aeris\Support\Copy::text('pages.backups.filters.environments.'.$target->name) }} @copy('pages.backups.table.option-overwrite-existing')</option>
                                                    @endforeach
                                                </select></label>
                                                <div class="dialog-actions">
                                                    <button type="button" class="button-secondary" x-on:click="$refs.confirmRestore.close()" autofocus :disabled="restoring">@copy('pages.backups.table.button-cancel')</button>
                                                    <button type="submit" class="button-danger" :disabled="restoring" x-text="restoring ? @js(\MM\Aeris\Support\Copy::text('pages.backups.table.action-starting')) : @js(\MM\Aeris\Support\Copy::text('pages.backups.table.title'))">@copy('pages.backups.table.title')</button>
                                                </div>
                                            </form>
                                        </x-aeris::modal>
                                    @elseif (! $localFilters)
                                        <a class="icon-action" href="{{ $siteUrl }}#backups" title="{{ \MM\Aeris\Support\Copy::text('pages.backups.table.title') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.backups.table.restore-label', ['site' => $backup->site_slug, 'environment' => $backup->environment]) }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-restore"></use></svg></a>
                                    @endif
                                @endif
                                <button class="icon-action danger" type="button" x-cloak x-on:click="$refs.confirmDeletion.showModal()" title="{{ \MM\Aeris\Support\Copy::text('pages.backups.table.title-2') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.backups.table.delete-label', ['site' => $backup->site_slug, 'environment' => $backup->environment]) }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></button>
                                <x-aeris::modal class="dialog-sm" x-ref="confirmDeletion" aria-labelledby="delete-backup-heading-{{ $backup->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmDeletion.close()">
                                    <div class="dialog-header">
                                        <h3 id="delete-backup-heading-{{ $backup->id }}">@copy('pages.backups.table.h3-delete-backup')</h3>
                                        <button type="button" class="dialog-close" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.backups.table.aria-label-close') }}" x-on:click="$refs.confirmDeletion.close()">×</button>
                                    </div>
                                    <p>@copy('pages.backups.table.delete-warning', ['site' => $backup->site_slug, 'environment' => $environmentLabel, 'date' => $backup->created_at?->format('Y-m-d H:i T')])</p>
                                    <form method="post" action="{{ route($deleteRoute, $deleteParameters + ['backup' => $backup->id]) }}" x-on:submit="if (deleting) $event.preventDefault(); else deleting = true">
                                        @csrf @method('DELETE')
                                        <input type="hidden" name="confirmation" value="delete">
                                        <div class="dialog-actions">
                                            <button type="button" class="button-secondary" x-on:click="$refs.confirmDeletion.close()" autofocus :disabled="deleting">@copy('pages.backups.table.button-cancel')</button>
                                            <button type="submit" class="button-danger" :disabled="deleting" x-text="deleting ? @js(\MM\Aeris\Support\Copy::text('pages.backups.table.action-deleting')) : @js(\MM\Aeris\Support\Copy::text('pages.backups.table.title-2'))">@copy('pages.backups.table.title-2')</button>
                                        </div>
                                    </form>
                                </x-aeris::modal>
                            </div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">@copy('pages.backups.table.td-no-backups-found')</td></tr>
            @endforelse
            @if ($localFilters && $backups->isNotEmpty())
                <tr x-cloak x-show="!Array.from($el.parentElement.querySelectorAll('[data-backup-row]')).some(row => matches(row.dataset))"><td colspan="8">@copy('pages.backups.table.td-no-backups-match-your-filters')</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</div>
