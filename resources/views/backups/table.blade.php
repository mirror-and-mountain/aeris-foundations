@php
    $organizationsEnabled = \MM\Aeris\Models\PortalSetting::current()->organizationsEnabled();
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
        } catch (error) {
            console.error('Automatic backup refresh failed.', error)
            this.unavailable = true
        } finally { this.checking = false }
    },
    init() { @if ($backups->contains(fn ($backup) => in_array($backup->state, ['queued', 'running', 'transferring'], true))) this.timer = setInterval(() => this.refresh(), 10000) @endif },
    destroy() { clearInterval(this.timer) }
}">
    @if ($localFilters)
        <div class="directory-filters" x-cloak>
            @include('aeris::backups.filters')
        </div>
    @endif
    <p class="notice error" role="status" x-cloak x-show="unavailable">Backups could not be refreshed. Reload this page to try again.</p>
    <div class="table-scroll">
        <table class="site-table">
            <thead><tr><th scope="col">Site</th><th scope="col">Environment</th><th scope="col">Organization</th><th scope="col">Status</th><th scope="col">Size</th><th scope="col">Created</th><th scope="col">Actions</th></tr></thead>
            <tbody>
            @forelse ($backups as $backup)
                @php
                    $siteUrl = $backup->site && $backup->site->organization_id === $backup->organization_id
                        && ($backup->organization_id === null || $organizationsEnabled)
                        ? ($backup->organization_id === null
                            ? route('sites.show', $backup->site_id)
                            : route($userArea ? 'user.organizations.sites.show' : 'organizations.sites.show', [$backup->organization_id, $backup->site_id]))
                        : null;
                @endphp
                <tr data-backup-row data-search="{{ mb_strtolower($backup->site_slug.' '.$backup->environment.' '.($backup->organization?->name ?? 'Local site')) }}" data-environment="{{ $backup->environment }}" data-state="{{ $backup->state }}" x-show="matches($el.dataset)">
                    <td>@if ($siteUrl)<a href="{{ $siteUrl }}">{{ $backup->site_slug }}</a>@else{{ $backup->site_slug }}@endif @if (! $backup->site_id)<span class="site-meta">Site removed</span>@endif</td>
                    <td>@if ($siteUrl && $backup->site_environment_id)<a href="{{ $siteUrl }}#environment-{{ $backup->site_environment_id }}">{{ ucfirst($backup->environment) }}</a>@else{{ ucfirst($backup->environment) }}@endif @if (! $backup->site_environment_id)<span class="site-meta">Environment removed</span>@endif</td>
                    <td>@if ($backup->organization && $organizationsEnabled)<a href="{{ route($userArea ? 'user.organizations.show' : 'organizations.show', $backup->organization_id) }}">{{ $backup->organization->name }}</a>@else{{ $backup->organization?->name ?? 'Local site' }}@endif</td>
                    <td>
                        <span class="status status-{{ $backup->state }}">{{ match ($backup->state) {
                            'queued' => 'Waiting', 'running' => 'Creating', 'transferring' => 'Saving',
                            'ready' => 'Complete', 'unknown' => 'Needs attention', default => ucfirst($backup->state),
                        } }}</span>
                        @if (! $backup->error && $backup->phase && in_array($backup->state, ['queued', 'running', 'transferring'], true))
                            <span class="site-meta">{{ ucfirst(str_replace('_', ' ', $backup->phase)) }}</span>
                            <div class="progress-track" role="progressbar" aria-label="Backup in progress"></div>
                        @endif
                        @if ($backup->error)<span class="site-meta">{{ $userArea ? 'Backup needs attention.' : $backup->error }}</span>@endif
                        @if ($backup->worker_cleanup_pending && ! $userArea)<span class="site-meta">Worker copy requires cleanup</span>@endif
                    </td>
                    <td>{{ $backup->size === null ? '—' : number_format($backup->size).' bytes' }}</td>
                    <td>{{ $backup->created_at?->format('Y-m-d H:i T') }}</td>
                    <td>
                        @if ($canDeleteBackups && in_array($backup->state, ['ready', 'failed'], true))
                            <div class="site-action-bar" x-data="{ deleting: false, restoring: false }">
                                @if ($backup->state === 'ready' && $siteUrl)
                                    @if (! empty($restoreRoute) && $restoreEnvironments->isNotEmpty())
                                        <button class="icon-action" type="button" x-cloak x-on:click="$refs.confirmRestore.showModal()" title="Restore backup" aria-label="Restore backup: {{ $backup->site_slug }} {{ $backup->environment }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-restore"></use></svg></button>
                                        <dialog class="policy-dialog confirmation-dialog" x-ref="confirmRestore" aria-labelledby="restore-backup-heading-{{ $backup->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmRestore.close()">
                                            <div class="policy-dialog-header">
                                                <h3 id="restore-backup-heading-{{ $backup->id }}">Restore backup?</h3>
                                                <button type="button" class="policy-close" aria-label="Close" x-on:click="$refs.confirmRestore.close()">×</button>
                                            </div>
                                            <p>This restores {{ ucfirst($backup->environment) }} from {{ $backup->created_at?->format('Y-m-d H:i T') }}. All destination files and its database will be replaced after a safety backup. It will be briefly unavailable.</p>
                                            <form method="post" action="{{ route($restoreRoute, $deleteParameters + ['backup' => $backup->id]) }}" x-on:submit="if (restoring) $event.preventDefault(); else restoring = true">
                                                @csrf
                                                <input type="hidden" name="confirmation" value="overwrite">
                                                <label>Destination<select name="destination" required>
                                                    @foreach ($restoreEnvironments as $target)
                                                        <option value="{{ $target->name }}" @selected($target->name === $backup->environment)>{{ ucfirst($target->name) }} — overwrite existing</option>
                                                    @endforeach
                                                </select></label>
                                                <div class="policy-dialog-actions">
                                                    <button type="button" class="button-secondary" x-on:click="$refs.confirmRestore.close()" autofocus :disabled="restoring">Cancel</button>
                                                    <button type="submit" class="button-danger" :disabled="restoring" x-text="restoring ? 'Starting…' : 'Restore backup'">Restore backup</button>
                                                </div>
                                            </form>
                                        </dialog>
                                    @elseif (! $localFilters)
                                        <a class="icon-action" href="{{ $siteUrl }}#backups" title="Restore backup" aria-label="Restore backup: {{ $backup->site_slug }} {{ $backup->environment }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-restore"></use></svg></a>
                                    @endif
                                @endif
                                <button class="icon-action danger" type="button" x-cloak x-on:click="$refs.confirmDeletion.showModal()" title="Delete backup" aria-label="Delete backup: {{ $backup->site_slug }} {{ $backup->environment }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></button>
                                <dialog class="policy-dialog confirmation-dialog" x-ref="confirmDeletion" aria-labelledby="delete-backup-heading-{{ $backup->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmDeletion.close()">
                                    <div class="policy-dialog-header">
                                        <h3 id="delete-backup-heading-{{ $backup->id }}">Delete backup?</h3>
                                        <button type="button" class="policy-close" aria-label="Close" x-on:click="$refs.confirmDeletion.close()">×</button>
                                    </div>
                                    <p>This deletes the backup of {{ $backup->site_slug }} ({{ ucfirst($backup->environment) }}) from {{ $backup->created_at?->format('Y-m-d H:i T') }}. It cannot be undone.</p>
                                    <form method="post" action="{{ route($deleteRoute, $deleteParameters + ['backup' => $backup->id]) }}" x-on:submit="if (deleting) $event.preventDefault(); else deleting = true">
                                        @csrf @method('DELETE')
                                        <input type="hidden" name="confirmation" value="delete">
                                        <div class="policy-dialog-actions">
                                            <button type="button" class="button-secondary" x-on:click="$refs.confirmDeletion.close()" autofocus :disabled="deleting">Cancel</button>
                                            <button type="submit" class="button-danger" :disabled="deleting" x-text="deleting ? 'Deleting…' : 'Delete backup'">Delete backup</button>
                                        </div>
                                    </form>
                                </dialog>
                            </div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">No backups found.</td></tr>
            @endforelse
            @if ($localFilters && $backups->isNotEmpty())
                <tr x-cloak x-show="!Array.from($el.parentElement.querySelectorAll('[data-backup-row]')).some(row => matches(row.dataset))"><td colspan="7">No backups match your filters.</td></tr>
            @endif
            </tbody>
        </table>
    </div>
    @if ($userArea && $backups->contains(fn ($backup) => (bool) $backup->error))
        @include('aeris::components.support-contact')
    @endif
</div>
