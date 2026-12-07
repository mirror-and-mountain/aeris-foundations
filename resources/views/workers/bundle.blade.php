@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.workers.bundle.text-build-worker-bundle'))

@section('content')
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
            costs: @js(\MM\Aeris\Workers\Services\WorkerBundleSizing::environmentCosts()),
            standard: @js(\MM\Aeris\Sites\Services\ResourcePlans::total(\MM\Aeris\Sites\Services\ResourcePlans::profiles()['standard'])),
            get valid() { return Number.isInteger(Number(this.cores)) && Number(this.cores) >= 1 && Number(this.cores) <= 1024 && Number.isInteger(Number(this.memory)) && Number(this.memory) >= 512 && Number(this.memory) <= 16777216; },
            get cpu() { let n = Number(this.cores) * 1000; return n - Math.max(250, Math.floor(n / 10)); },
            get ram() { let n = Number(this.memory); return n - Math.max(256, Math.floor(n / 10)); },
            fit(cost) { return Math.min(Math.floor(this.cpu / cost.cpu_millis), Math.floor(this.ram / cost.memory_mb)); }
        }">
            <legend>Optional host resource planning</legend>
            <p>Enter the resources available to the container host. The bundle will suggest an initial CPU and RAM budget and advertise Aeris recommended sizes. The installer checks the actual host and lets you change the budget and logical-site ceiling. Leave both fields blank for the existing installer defaults.</p>
            <label for="host_cpu_cores">Container host CPU cores</label>
            <input id="host_cpu_cores" name="host_cpu_cores" type="number" min="1" max="1024" x-model="cores">
            <label for="host_memory_mb">Container host RAM (MiB)</label>
            <input id="host_memory_mb" name="host_memory_mb" type="number" min="512" max="16777216" x-model="memory">
            <div x-show="valid" x-cloak>
                <p>Suggested site budget: <strong x-text="cpu"></strong> millicores and <strong x-text="ram"></strong> MiB.
                    Suggested logical-site ceiling: <strong x-text="Math.max(1, fit(standard))"></strong>.</p>
                <p>This reserves 10% of CPU and RAM for the host, with minimums of 250 millicores and 256 MiB. Leave more headroom on shared hosts. The site ceiling is not a reservation.</p>
                <table>
                    <caption>Estimated number of identical running environments on an otherwise empty worker</caption>
                    <thead><tr><th scope="col">Size</th><th scope="col">Development</th><th scope="col">Staging</th><th scope="col">Production</th></tr></thead>
                    <tbody>
                        <template x-for="(plan, size) in costs" :key="size">
                            <tr><th scope="row" x-text="size"></th><td x-text="fit(plan.development)"></td><td x-text="fit(plan.staging)"></td><td x-text="fit(plan.production)"></td></tr>
                        </template>
                    </tbody>
                </table>
                <p>These are CPU/RAM estimates, not guarantees; actual mixes, logical-site limits, disk and other workloads reduce capacity. A zero means that size cannot fit even once. Disk quotas are configured separately.</p>
                <p>Run <code>./install.sh</code> to review the suggested budget. Override it with <code>--cpu-millis</code>, <code>--memory-mb</code> and <code>--max-sites</code>; use <code>--size-presets none</code> to disable recommended sizes. The bundle includes these instructions.</p>
                <p>To customize the sizes themselves, configure an operator-controlled JSON file using <code>AERIS_SIZE_PROFILES_FILE</code> in the Linux service drop-in or macOS launch agent and restart the worker. See the worker README for the required format.</p>
                <p>Resource defaults require a worker version supporting bundle resource sizing; older versions cannot use them.</p>
            </div>
        </fieldset>
        <button type="submit">@copy('pages.workers.bundle.button-queue-private-bundle-build')</button>
    </form>
@endsection
