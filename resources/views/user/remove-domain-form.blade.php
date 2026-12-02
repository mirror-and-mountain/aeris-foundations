<p>This removes the domain from this organization, but does not change DNS records. If a site is using it, change that site's address first.</p>
<form method="post" action="{{ route($domainRoutePrefix.'.domains.destroy', [$organization->id, $domain->id]) }}">
    @csrf @method('DELETE')
    @if ($domainRoutePrefix === 'organizations')
        <label>Type {{ $domain->hostname }} to confirm removal<input name="confirmation" required></label>
    @endif
    <button class="button button-danger" type="submit">Remove {{ $domain->hostname }}</button>
</form>
