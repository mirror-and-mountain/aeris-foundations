@extends('aeris::layouts.customer')
@section('title', $site->title)
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> / {{ $site->title }}</nav>
    <h1>{{ $site->title }}</h1>
    <div class="card table-scroll"><table><thead><tr><th scope="col">@copy('pages.customer-portals.environment')</th><th scope="col">@copy('pages.customer-portals.status')</th><th scope="col">@copy('pages.customer-portals.address')</th></tr></thead><tbody>
        @forelse ($site->environments as $environment)
            <tr><td>{{ ucfirst($environment->name) }}</td><td>{{ $environment->status }}</td><td>@if ($environment->url)<a href="{{ $environment->url }}" rel="noopener noreferrer">{{ $environment->url }}</a>@else — @endif</td></tr>
        @empty <tr><td colspan="3">@copy('pages.customer-portals.no-environments')</td></tr> @endforelse
    </tbody></table></div>
@endsection
