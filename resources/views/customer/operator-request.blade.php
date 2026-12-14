@extends('aeris::layouts.app')
@section('title', 'Review site request')
@section('content')
    <h1>Review site request</h1>
    <div class="card">
        <p>Organization: {{ $siteRequest->organization->name }}</p>
        <p>Site: {{ $siteRequest->title }} ({{ $siteRequest->slug }})</p>
        <p>Administrator: {{ $siteRequest->admin_user }} ({{ $siteRequest->admin_email }})</p>
        <p>Plan: {{ $siteRequest->plan_snapshot['name'] }} — {{ $siteRequest->plan_snapshot['currency'] }} {{ $siteRequest->plan_snapshot['price'] }} / {{ $siteRequest->plan_snapshot['period'] }}</p>
        <p>Requested environments:</p><ul>@foreach ($siteRequest->plan_snapshot['environments'] as $name => $size)<li>{{ ucfirst($name) }}: {{ $size['name'] }}</li>@endforeach</ul>
        <p>Status: {{ $siteRequest->status }}. Operator notification: {{ $siteRequest->notification_status }}.</p>
        @if ($siteRequest->review_note)<p>{{ $siteRequest->review_note }}</p>@endif
        @if ($siteRequest->purchase)<p><a href="{{ route('billing-recovery.show', $siteRequest->purchase->id) }}">Inspect payment and recovery status</a></p>@endif
        @if ($siteRequest->site_id)<p><a href="{{ route('organizations.sites.show', [$siteRequest->organization_id, $siteRequest->site_id]) }}">Inspect retained site</a></p>@endif
    </div>
    @if ($siteRequest->status === 'pending')
        <form class="card" method="post" action="{{ route('customer-requests.provision', $siteRequest->id) }}">
            @csrf
            <h2>Provision on an assigned worker</h2>
            <p>Check capacity and arrange delivery of the administrator password securely. The password is not saved in this portal. <a href="{{ route('organizations.settings', $siteRequest->organization_id) }}">Assign workers to this organization</a>.</p>
            <label for="worker">Worker</label><select id="worker" name="worker_connection_id" required><option value="">Select a worker</option>
                @foreach ($workers as $assignment)<option value="{{ $assignment->worker_connection_id }}">{{ $assignment->workerConnection->name }}</option>@endforeach
            </select>
            @include('aeris::sites.partials.backup-location-select')
            <label for="password">Administrator password</label><input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
            <label for="password_confirmation">Confirm password</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
            <button type="submit" @disabled($workers->isEmpty())>Provision site</button>
        </form>
        <form class="card" method="post" action="{{ route('customer-requests.reject', $siteRequest->id) }}">
            @csrf
            <h2>Reject request</h2>
            <label for="review_note">Reason</label><textarea id="review_note" name="review_note" maxlength="2000"></textarea>
            <button type="submit">Reject request</button>
        </form>
    @endif
@endsection
