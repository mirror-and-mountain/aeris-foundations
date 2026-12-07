<p>@copy('pages.organizations.domains.removal-effects')</p>
<form method="post" action="{{ route($domainRoutePrefix.'.domains.destroy', [$organization->id, $domain->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
    @csrf @method('DELETE')
    @if ($domainRoutePrefix === 'organizations')
        <label>@copy('forms.organizations.remove-domain.type') {{ $domain->hostname }} @copy('forms.organizations.remove-domain.to-confirm-removal')<input name="confirmation" required></label>
    @endif
    <div class="form-actions dialog-actions">
        @if ($showCancel ?? true)<button type="button" class="button button-secondary" x-on:click="$refs.confirmRemoval.close()" :disabled="busy" autofocus>@copy('pages.organizations.domains.cancel')</button>@endif
        <button class="button button-danger" type="submit" :disabled="busy">@copy('pages.organizations.domains.remove') {{ $domain->hostname }}</button>
    </div>
</form>
