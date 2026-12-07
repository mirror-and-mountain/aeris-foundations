@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.sites.delete.delete-site'))

@section('content')
    <p><a href="{{ route(\MM\Aeris\Portal\Models\PortalSetting::current()->organizationsEnabled() ? 'sites.local' : 'sites.index') }}" wire:navigate>@copy('pages.sites.delete.all-sites')</a></p>
    <h1>@copy('pages.sites.delete.delete-value', ['value' => $site->title])</h1>
    <div class="notice error">
        @copy('pages.sites.delete.this-permanently-deletes-the-development-site-s-containers-database-volu')
    </div>
    <p>@copy('pages.shared.deletion.cloudflare-cleanup')</p>
    <form class="card" method="post" action="{{ route('sites.destroy', $site) }}" x-data="{ busy: false }" x-on:submit="busy = true">
        @csrf
        @method('DELETE')
        <label for="confirmation">@copy('pages.sites.delete.type') <strong>{{ $site->slug }}</strong> @copy('pages.sites.delete.to-confirm')</label>
        <input id="confirmation" name="confirmation" autocomplete="off" required>
        <button class="button button-danger" type="submit" :disabled="busy"><span x-show="!busy">@copy('pages.sites.delete.permanently-delete-site')</span><span class="spinner" x-cloak x-show="busy">@copy('pages.sites.delete.deleting-site')</span></button>
    </form>
@endsection
