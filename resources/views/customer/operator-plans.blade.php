@extends('aeris::layouts.app')
@section('title', 'Plans')
@section('content')
    <h1>Customer plans</h1>
    <p>Prices use minor currency units. Existing requests keep their original terms. Configure environment sizes under Infrastructure; confirm worker capacity before provisioning.</p>
    <p><a class="button" href="{{ route('customer-plans.create') }}">Create plan</a></p>
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">Plan</th><th scope="col">Environments</th><th scope="col">Prices</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
        <tbody>
        @forelse ($plans as $plan)
            <tr>
                <td><a href="{{ route('customer-plans.edit', $plan->id) }}">{{ $plan->name }}</a></td>
                <td>@foreach ($plan->environments as $environment => $size) <div>{{ ucfirst($environment) }}: {{ $size }}</div> @endforeach</td>
                <td>{{ $plan->currency }} @if ($plan->monthly_price !== null) {{ $plan->monthly_price }} / month @endif @if ($plan->yearly_price !== null) {{ $plan->yearly_price }} / year @endif</td>
                <td>{{ $plan->archived_at ? 'Archived' : ($plan->enabled ? 'Enabled' : 'Disabled') }}</td>
                <td><div class="action-bar">
                    @unless ($plan->archived_at)
                        <a class="icon-action" href="{{ route('customer-plans.edit', $plan->id) }}" title="Edit {{ $plan->name }}" aria-label="Edit {{ $plan->name }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a>
                        <form method="post" action="{{ route('customer-plans.archive', $plan->id) }}">@csrf<button class="icon-action danger" type="submit" title="Archive {{ $plan->name }}" aria-label="Archive {{ $plan->name }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></button></form>
                    @endunless
                </div></td>
            </tr>
        @empty
            <tr><td colspan="5">No plans have been created.</td></tr>
        @endforelse
        </tbody>
    </table></div>
@endsection
