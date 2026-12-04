<p>@copy('user.organization-domains.removal-effects')</p>
<form method="post" action="{{ route($domainRoutePrefix.'.domains.destroy', [$organization->id, $domain->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
    @csrf @method('DELETE')
    @if ($domainRoutePrefix === 'organizations')
        <label>@copy('user.remove-domain-form.type') {{ $domain->hostname }} @copy('user.remove-domain-form.to-confirm-removal')<input name="confirmation" required></label>
    @endif
    <div class="form-actions policy-dialog-actions">
        @if ($showCancel ?? true)<button type="button" class="button button-secondary" x-on:click="$refs.confirmRemoval.close()" :disabled="busy" autofocus>@copy('user.organization-domains.cancel')</button>@endif
        <button class="button button-danger" type="submit" :disabled="busy">@copy('user.organization-domains.remove') {{ $domain->hostname }}</button>
    </div>
</form>
