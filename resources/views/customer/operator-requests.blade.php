@extends('aeris::layouts.app')
@section('title', 'Site requests')
@section('content')
    <h1>Customer site requests</h1>
    <div class="card table-scroll"><table><thead><tr><th scope="col">Organization</th><th scope="col">Site</th><th scope="col">Plan</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead><tbody>
        @forelse ($requests as $siteRequest)
            <tr><td>{{ $siteRequest->organization->name }}</td><td>{{ $siteRequest->title }}</td><td>{{ $siteRequest->plan_snapshot['name'] }}</td><td>{{ $siteRequest->status }}</td>
                <td><a class="icon-action" href="{{ route('customer-requests.show', $siteRequest->id) }}" title="Review {{ $siteRequest->title }}" aria-label="Review {{ $siteRequest->title }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a></td></tr>
        @empty <tr><td colspan="5">No customer site requests.</td></tr> @endforelse
    </tbody></table></div>
@endsection
