@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.workers.bundle.text-build-worker-bundle'))

@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('workers.index') }}">@copy('pages.workers.show.a-worker-connections')</a> / <span aria-current="page">@copy('pages.workers.bundle.text-build-worker-bundle')</span></nav>
    <h1>@copy('pages.workers.bundle.text-build-worker-bundle') @include('aeris::guides.trigger', ['guide' => 'workers.bundle.setup', 'title' => \MM\Aeris\Support\Copy::text('pages.workers.bundle.text-build-worker-bundle')])</h1>
    <p>@copy('pages.workers.bundle.p-protect-this-download-it-contains-the-worker') <a href="{{ route('workers.index') }}">@copy('pages.workers.bundle.a-worker-connections')</a> @copy('pages.workers.bundle.p-and-select-test-connection-registration-alone-does')</p>
    <form method="post" action="{{ route('workers.bundle.store') }}">
        @csrf
        <label for="name">@copy('pages.workers.bundle.label-worker-name')</label>
        <input id="name" name="name" maxlength="100" required value="{{ old('name') }}">
        <label for="url">@copy('pages.workers.bundle.label-reachable-https-worker-url-including-api-port')</label>
        <input id="url" name="url" type="url" placeholder="{{ \MM\Aeris\Support\Copy::text('pages.workers.bundle.placeholder-https-worker-example-com-8443') }}" required value="{{ old('url') }}">
        <label for="version">@copy('pages.workers.bundle.label-source-version-tag')</label>
        <input id="version" name="version" placeholder="{{ \MM\Aeris\Support\Copy::text('pages.workers.bundle.placeholder-v1-2-3') }}" maxlength="100" required value="{{ old('version') }}">
        <label for="os">@copy('pages.workers.bundle.label-operating-system')</label>
        <select id="os" name="os"><option value="linux">@copy('pages.workers.bundle.option-linux')</option><option value="darwin">@copy('pages.workers.bundle.option-macos')</option></select>
        <label for="arch">@copy('pages.workers.bundle.label-architecture')</label>
        <select id="arch" name="arch"><option value="amd64">@copy('pages.workers.bundle.option-amd64-intel-amd')</option><option value="arm64">@copy('pages.workers.bundle.option-arm64-apple-silicon-arm')</option></select>
        <fieldset x-data="{
            cores: @js(old('host_cpu_cores', '')), memory: @js(old('host_memory_mb', '')),
            costs: @js(\MM\Aeris\Sites\Services\EnvironmentSizes::current()),
            get valid() { return Number.isInteger(Number(this.cores)) && Number(this.cores) >= 1 && Number(this.cores) <= 1024 && Number.isInteger(Number(this.memory)) && Number(this.memory) >= 512 && Number(this.memory) <= 16777216; },
            get cpu() { let n = Number(this.cores) * 1000; return n - Math.max(250, Math.floor(n / 10)); },
            get ram() { let n = Number(this.memory); return n - Math.max(256, Math.floor(n / 10)); },
            fit(cost) { return Math.min(Math.floor(this.cpu / cost.cpu_millis), Math.floor(this.ram / cost.memory_mb)); }
        }">
            <legend>@copy('pages.workers.bundle.planning-title')</legend>
            <p>@copy('pages.workers.bundle.resource-planning-help')</p>
            <label for="host_cpu_cores">@copy('pages.workers.bundle.planning-cpu')</label>
            <input id="host_cpu_cores" name="host_cpu_cores" type="number" min="1" max="1024" x-model="cores">
            <label for="host_memory_mb">@copy('pages.workers.bundle.planning-memory')</label>
            <input id="host_memory_mb" name="host_memory_mb" type="number" min="512" max="16777216" x-model="memory">
            <div x-show="valid" x-cloak>
                <p>@copy('pages.workers.bundle.planning-allowance') <strong x-text="cpu"></strong> millicores / <strong x-text="ram"></strong> MiB.</p>
                <p>@copy('pages.workers.bundle.planning-headroom')</p>
                <table>
                    <caption>@copy('pages.workers.bundle.planning-estimate')</caption>
                    <thead><tr><th scope="col">@copy('pages.workers.bundle.planning-environment')</th><th scope="col">@copy('pages.workers.bundle.planning-size')</th><th scope="col">@copy('pages.workers.bundle.planning-count')</th></tr></thead>
                    <tbody>
                        @foreach (\MM\Aeris\Sites\Services\ResourcePlans::ENVIRONMENTS as $environment)
                            <template x-for="size in costs.{{ $environment }}" :key="size.id">
                                <tr><td>{{ ucfirst($environment) }}</td><th scope="row" x-text="size.name"></th><td x-text="fit(size)"></td></tr>
                            </template>
                        @endforeach
                    </tbody>
                </table>
                <p>@copy('pages.workers.bundle.planning-limits')</p>
                <p>@copy('pages.workers.bundle.planning-version')</p>
            </div>
            <p>@copy('pages.workers.bundle.install-sizing-help')</p>
            <p>@copy('pages.workers.bundle.custom-sizes-help')</p>
        </fieldset>
        <button type="submit">@copy('pages.workers.bundle.button-queue-private-bundle-build')</button>
    </form>
@endsection
