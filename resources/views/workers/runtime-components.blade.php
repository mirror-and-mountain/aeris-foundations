<h3>@copy('pages.workers.runtime.components')</h3>
@if (! isset($manifest['versions']))
    <p>@copy('pages.workers.runtime.components-unavailable')</p>
@else
    <table class="data-table">
        <thead>
            <tr>
                <th scope="col">@copy('pages.workers.runtime.component')</th>
                <th scope="col">amd64</th>
                <th scope="col">arm64</th>
            </tr>
        </thead>
        <tbody>
            @foreach (['php' => 'php', 'wp_cli' => 'wp-cli', 'composer' => 'composer', 'node' => 'node', 'npm' => 'npm'] as $key => $label)
                <tr>
                    <th scope="row">{{ \MM\Aeris\Support\Copy::text('pages.workers.runtime.'.$label) }}</th>
                    <td>{{ $manifest['versions']['amd64'][$key] }}</td>
                    <td>{{ $manifest['versions']['arm64'][$key] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p>@copy('pages.workers.runtime.development-components')</p>
@endif
