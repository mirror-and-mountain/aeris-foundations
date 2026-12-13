@extends('aeris::layouts.customer')
@section('title', $organization->name)
@section('content')
    <h1>{{ $organization->name }}</h1>
    <h2>@copy('pages.customer-portals.sites')</h2>
    <div class="card table-scroll"><table><thead><tr><th scope="col">Site</th><th scope="col">Environments</th><th scope="col">Actions</th></tr></thead><tbody>
        @forelse ($sites as $site)
            <tr><td>{{ $site->title }}</td><td>{{ $site->environments->pluck('name')->join(', ') }}</td><td><a class="icon-action" href="{{ route('customer.sites.show', [$organization->id, $site->id]) }}" title="Open {{ $site->title }}" aria-label="Open {{ $site->title }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a></td></tr>
        @empty <tr><td colspan="3">@copy('pages.customer-portals.empty-sites')</td></tr> @endforelse
    </tbody></table></div>
    @if ($membership->role === 'owner')
        <p><a href="{{ route('customer.billing.show', $organization->id) }}">@copy('pages.customer-portals.billing')</a></p>
        <h2>@copy('pages.customer-portals.members')</h2>
        <div class="card table-scroll"><table><thead><tr><th scope="col">Customer</th><th scope="col">Role and assignments</th><th scope="col">Actions</th></tr></thead><tbody>
            @foreach ($members as $member)
                <tr><td>{{ $member->user->name }}<br>{{ $member->user->email }}</td>
                    <td><form id="member-{{ $member->id }}" method="post" action="{{ route('customer.members.update', [$organization->id, $member->id]) }}" x-data="{ role: @js($member->role) }">
                        @csrf @method('PATCH')
                        <label>Role<select name="role" x-model="role"><option value="owner">Owner</option><option value="reader">Reader</option><option value="site_admin">Site Administrator</option></select></label>
                        <fieldset :disabled="role !== 'site_admin'"><legend>Assigned sites (required for Site Administrator)</legend>
                            @foreach ($sites as $site)<label class="checkbox-label"><input type="checkbox" name="site_ids[]" value="{{ $site->id }}" @checked($member->sites->contains('id', $site->id))> {{ $site->title }}</label>@endforeach
                        </fieldset>
                    </form></td>
                    <td><div class="action-bar"><button class="icon-action" type="submit" form="member-{{ $member->id }}" title="Save {{ $member->user->name }}" aria-label="Save {{ $member->user->name }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></button>
                        <form method="post" action="{{ route('customer.members.destroy', [$organization->id, $member->id]) }}">@csrf @method('DELETE')<button class="icon-action danger" type="submit" title="Remove {{ $member->user->name }}" aria-label="Remove {{ $member->user->name }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></button></form>
                    </div></td>
                </tr>
            @endforeach
        </tbody></table></div>
        <form class="card" method="post" action="{{ route('customer.invitations.store', $organization->id) }}" x-data="{ role: 'reader' }">
            @csrf
            <h2>@copy('pages.customer-portals.invite-customer')</h2>
            <label for="invite-email">Email</label><input id="invite-email" name="email" type="email" maxlength="254" required>
            <label for="invite-role">Role</label><select id="invite-role" name="role" x-model="role"><option value="reader">Reader</option><option value="owner">Owner</option><option value="site_admin">Site Administrator</option></select>
            <fieldset :disabled="role !== 'site_admin'"><legend>Assigned sites (required for Site Administrator)</legend>
                @foreach ($sites as $site)<label class="checkbox-label"><input type="checkbox" name="site_ids[]" value="{{ $site->id }}"> {{ $site->title }}</label>@endforeach
            </fieldset>
            <button type="submit">@copy('pages.customer-portals.send-invitation')</button>
        </form>
        <h2>@copy('pages.customer-portals.site-requests')</h2>
        <div class="card table-scroll"><table><thead><tr><th scope="col">Site</th><th scope="col">Plan</th><th scope="col">Status</th></tr></thead><tbody>
            @forelse ($requests as $siteRequest)<tr><td>{{ $siteRequest->title }}</td><td>{{ $siteRequest->plan_snapshot['name'] }}</td><td>{{ $siteRequest->status }}</td></tr>
            @empty <tr><td colspan="3">@copy('pages.customer-portals.empty-requests')</td></tr> @endforelse
        </tbody></table></div>
        @if (in_array($mode, ['request', 'purchase'], true))
            <form class="card" method="post" action="{{ route($mode === 'request' ? 'customer.requests.store' : 'customer.checkout.store', $organization->id) }}">
                @csrf
                <h2>@copy($mode === 'request' ? 'pages.customer-portals.request-site' : 'pages.customer-portals.purchase-site')</h2>
                <label for="plan">Plan</label><select id="plan" name="plan" required><option value="">Select a plan</option>
                    @foreach ($plans as $plan)<option value="{{ $plan->id }}">{{ $plan->name }} ({{ $plan->currency }}, minor units:@if ($plan->monthly_price) {{ $plan->monthly_price }} / month @endif @if ($plan->yearly_price) {{ $plan->yearly_price }} / year @endif)</option>@endforeach
                </select>
                <label for="period">Billing period</label><select id="period" name="period"><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select>
                <label for="title">Site title</label><input id="title" name="title" maxlength="160" required>
                <label for="slug">Site slug</label><input id="slug" name="slug" maxlength="41" pattern="[a-z0-9][a-z0-9_-]*" required>
                <label for="admin_user">Administrator username</label><input id="admin_user" name="admin_user" maxlength="60" required>
                <label for="admin_email">Administrator email</label><input id="admin_email" name="admin_email" type="email" maxlength="254" required>
                @if ($mode === 'purchase')
                    <label for="password">Site administrator password</label><input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
                    <label for="password_confirmation">Confirm administrator password</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
                    <p>Your password is encrypted temporarily for provisioning and removed afterward; it is never sent to Stripe.</p>
                @else
                    <p>No administrator password is collected with a request. An operator will arrange provisioning.</p>
                @endif
                <button type="submit" @disabled($plans->isEmpty())>@copy($mode === 'request' ? 'pages.customer-portals.request-site' : 'pages.customer-portals.continue-checkout')</button>
            </form>
        @endif
        @foreach ($purchases as $purchase)
            @if ($purchase->state === 'checkout' && $purchase->checkout_expires_at?->isFuture())
                <p><a href="{{ route('customer.checkout.show', [$organization->id, $purchase->id]) }}">Resume checkout for {{ $purchase->siteRequest->title }}</a></p>
                <form method="post" action="{{ route('customer.checkout.cancel', [$organization->id, $purchase->id]) }}">@csrf<button type="submit" class="button-secondary">Cancel checkout for {{ $purchase->siteRequest->title }}</button></form>
            @elseif ($purchase->recovery_note)
                <p class="notice">{{ $purchase->siteRequest->title }}: {{ $purchase->recovery_note }}</p>
            @endif
        @endforeach
    @endif
@endsection
