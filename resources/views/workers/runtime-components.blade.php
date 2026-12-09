<h3>@copy('pages.workers.runtime.components')</h3>
<table class="data-table">
    <thead>
        <tr>
            <th scope="col">@copy('pages.workers.runtime.component')</th>
            <th scope="col">amd64</th>
            <th scope="col">arm64</th>
        </tr>
    </thead>
    <tbody>
        <tr>
            <th scope="row">@copy('pages.workers.runtime.database')</th>
            <td colspan="2">{{ $manifest['mariadb_series'] }}</td>
        </tr>
        @if (isset($manifest['versions']))
            @foreach (['php' => 'php', 'wp_cli' => 'wp-cli', 'composer' => 'composer', 'node' => 'node', 'npm' => 'npm'] as $key => $label)
                <tr>
                    <th scope="row">{{ \MM\Aeris\Support\Copy::text('pages.workers.runtime.'.$label) }}</th>
                    <td>{{ $manifest['versions']['amd64'][$key] }}</td>
                    <td>{{ $manifest['versions']['arm64'][$key] }}</td>
                </tr>
            @endforeach
        @endif
    </tbody>
</table>
@if (isset($manifest['versions']))
    <p>@copy('pages.workers.runtime.development-components')</p>
@else
    <p>@copy('pages.workers.runtime.components-unavailable')</p>
@endif
