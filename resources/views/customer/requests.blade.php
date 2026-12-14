@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.site-requests'))
@section('content')
    <h1>@copy('pages.customer-portals.site-requests')</h1>
    <div class="card table-scroll">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">@copy('pages.customer-portals.site')</th>
                    <th scope="col">@copy('pages.customer-portals.request-organization')</th>
                    <th scope="col">@copy('pages.customer-portals.request-plan')</th>
                    <th scope="col">@copy('pages.customer-portals.status')</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($requests as $siteRequest)
                    <tr>
                        <td><a href="{{ $siteRequest->site && (int) $siteRequest->site->organization_id === (int) $siteRequest->organization_id ? route('customer.sites.show', [$siteRequest->organization_id, $siteRequest->site_id]) : route('customer.organizations.requests', $siteRequest->organization_id) }}">{{ $siteRequest->title }}</a></td>
                        <td><a href="{{ route('customer.organizations.show', $siteRequest->organization_id) }}">{{ $siteRequest->organization->name }}</a></td>
                        <td>{{ $siteRequest->plan_snapshot['name'] }}</td>
                        <td>{{ $siteRequest->status }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">@copy('pages.customer-portals.empty-requests')</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
