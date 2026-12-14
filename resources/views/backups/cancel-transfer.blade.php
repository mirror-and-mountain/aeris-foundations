<div class="action-bar" x-data="{ busy: false }">
    <button type="button" class="icon-action danger" title="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.cancel-transfer') }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.shared.issues.actions.cancel-transfer') }}" x-on:click="$refs.cancelTransfer.showModal()"><svg class="action-icon" aria-hidden="true"><use href="#icon-stop"></use></svg></button>
    <x-aeris::modal class="dialog-sm" x-ref="cancelTransfer" aria-labelledby="cancel-transfer-{{ $cancelBackupId }}" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.cancelTransfer.close()">
        <div class="dialog-header"><h3 id="cancel-transfer-{{ $cancelBackupId }}">@copy('pages.sites.show.operation-review.cancel-transfer-heading')</h3></div>
        <p>@copy('pages.sites.show.operation-review.cancel-transfer-warning')</p>
        <form method="post" action="{{ route($cancelTransferRoute, $cancelTransferParameters + ['backup' => $cancelBackupId]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
            @csrf
            <label>@copy('pages.sites.show.operation-review.cancel-transfer-confirm', ['slug' => $cancelSiteSlug])<input name="confirmation" required autocomplete="off"></label>
            <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.cancelTransfer.close()" :disabled="busy">@copy('pages.sites.show.recovery-status.cancel')</button><button type="submit" class="button-danger" :disabled="busy">@copy('pages.sites.show.operation-review.cancel-transfer')</button></div>
        </form>
    </x-aeris::modal>
</div>
