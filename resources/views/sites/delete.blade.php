@extends('aeris::sites.layout')

@section('title', 'Delete site')

@section('content')
    <p><a href="{{ route(\MM\Aeris\Models\PortalSetting::current()->organizationsEnabled() ? 'sites.local' : 'sites.index') }}" wire:navigate>← All sites</a></p>
    <h1>Delete {{ $site->title }}</h1>
    <div class="notice error">
        This permanently deletes the development site's containers, database volume and files from the worker.
        This cannot be undone. Back up anything you need first.
    </div>
    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <form class="card" method="post" action="{{ route('sites.destroy', $site) }}" x-data="{ busy: false }" x-on:submit="busy = true">
        @csrf
        @method('DELETE')
        <label for="confirmation">Type <strong>{{ $site->slug }}</strong> to confirm</label>
        <input id="confirmation" name="confirmation" autocomplete="off" required>
        <button class="button button-danger" type="submit" :disabled="busy"><span x-show="!busy">Permanently delete site</span><span class="spinner" x-cloak x-show="busy">Deleting site…</span></button>
    </form>
@endsection
