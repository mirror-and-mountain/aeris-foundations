@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('workers.bundle.text-build-worker-bundle'))

@section('content')
    <h1>@copy('workers.bundle.text-build-worker-bundle') @include('aeris::guides.trigger', ['guide' => 'workers.bundle.setup', 'title' => \MM\Aeris\Support\Copy::text('workers.bundle.text-build-worker-bundle')])</h1>
    <p>@copy('workers.bundle.p-protect-this-download-it-contains-the-worker') <a href="{{ route('workers.index') }}">@copy('workers.bundle.a-worker-connections')</a> @copy('workers.bundle.p-and-select-test-connection-registration-alone-does')</p>
    <form method="post" action="{{ route('workers.bundle.store') }}">
        @csrf
        <label for="name">@copy('workers.bundle.label-worker-name')</label>
        <input id="name" name="name" maxlength="100" required value="{{ old('name') }}">
        <label for="url">@copy('workers.bundle.label-reachable-https-worker-url-including-api-port')</label>
        <input id="url" name="url" type="url" placeholder="{{ \MM\Aeris\Support\Copy::text('workers.bundle.placeholder-https-worker-example-com-8443') }}" required value="{{ old('url') }}">
        <label for="version">@copy('workers.bundle.label-source-version-tag')</label>
        <input id="version" name="version" placeholder="{{ \MM\Aeris\Support\Copy::text('workers.bundle.placeholder-v1-2-3') }}" maxlength="100" required value="{{ old('version') }}">
        <label for="os">@copy('workers.bundle.label-operating-system')</label>
        <select id="os" name="os"><option value="linux">@copy('workers.bundle.option-linux')</option><option value="darwin">@copy('workers.bundle.option-macos')</option></select>
        <label for="arch">@copy('workers.bundle.label-architecture')</label>
        <select id="arch" name="arch"><option value="amd64">@copy('workers.bundle.option-amd64-intel-amd')</option><option value="arm64">@copy('workers.bundle.option-arm64-apple-silicon-arm')</option></select>
        <button type="submit">@copy('workers.bundle.button-queue-private-bundle-build')</button>
    </form>
@endsection
