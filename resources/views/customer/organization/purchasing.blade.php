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
