@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('sites.delete.delete-site'))

@section('content')
    <p><a href="{{ route(\MM\Aeris\Models\PortalSetting::current()->organizationsEnabled() ? 'sites.local' : 'sites.index') }}" wire:navigate>@copy('sites.delete.all-sites')</a></p>
    <h1>@copy('sites.delete.delete-value', ['value' => $site->title])</h1>
    <div class="notice error">
        @copy('sites.delete.this-permanently-deletes-the-development-site-s-containers-database-volu')
    </div>
    <p>@copy('common.deletion.cloudflare-cleanup')</p>
    <form class="card" method="post" action="{{ route('sites.destroy', $site) }}" x-data="{ busy: false }" x-on:submit="busy = true">
        @csrf
        @method('DELETE')
        <label for="confirmation">@copy('sites.delete.type') <strong>{{ $site->slug }}</strong> @copy('sites.delete.to-confirm')</label>
        <input id="confirmation" name="confirmation" autocomplete="off" required>
        <button class="button button-danger" type="submit" :disabled="busy"><span x-show="!busy">@copy('sites.delete.permanently-delete-site')</span><span class="spinner" x-cloak x-show="busy">@copy('sites.delete.deleting-site')</span></button>
    </form>
@endsection
