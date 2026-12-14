@extends('aeris::layouts.app')
@section('title', 'Site requests')
@section('content')
    <h1>@copy('pages.customer-portals.requests')</h1>
    <p class="mb-5 text-fg-muted">@copy('pages.customer-portals.requests-description')</p>
    <div class="card table-scroll"><table><thead><tr><th scope="col">@copy('pages.customer-portals.request-organization')</th><th scope="col">@copy('pages.customer-portals.site')</th><th scope="col">@copy('pages.customer-portals.request-plan')</th><th scope="col">@copy('pages.customer-portals.status')</th><th scope="col">@copy('pages.customer-portals.actions')</th></tr></thead><tbody>
        @forelse ($requests as $siteRequest)
            <tr><td><a href="{{ route('organizations.show', $siteRequest->organization_id) }}">{{ $siteRequest->organization->name }}</a></td><td><a href="{{ route('customer-requests.show', $siteRequest->id) }}">{{ $siteRequest->title }}</a></td><td>@if ($siteRequest->portal_plan_id)<a href="{{ route('customer-plans.edit', $siteRequest->portal_plan_id) }}">{{ $siteRequest->plan_snapshot['name'] }}</a>@else {{ $siteRequest->plan_snapshot['name'] }} @endif</td><td><span class="status">{{ str_replace('_', ' ', $siteRequest->status) }}</span></td>
                <td class="py-0 align-middle"><a class="icon-action" href="{{ route('customer-requests.show', $siteRequest->id) }}" title="@copy('pages.customer-portals.request-review'): {{ $siteRequest->title }}" aria-label="@copy('pages.customer-portals.request-review'): {{ $siteRequest->title }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a></td></tr>
        @empty <tr><td colspan="5">@copy('pages.customer-portals.empty-requests')</td></tr> @endforelse
    </tbody></table></div>
@endsection
