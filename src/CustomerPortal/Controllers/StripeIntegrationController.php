<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Models\Integration;

class StripeIntegrationController extends Controller
{
    /**
     * Show Stripe setup without disclosing stored credentials.
     *
     * @return View Operator integration settings.
     */
    public function show(): View
    {
        return view('aeris::customer.stripe', ['integration' => Integration::where('provider', 'stripe')->first()]);
    }

    /**
     * Save encrypted Stripe credentials; do not silently switch billing accounts.
     *
     * @param  Request  $request  Secret and signing keys.
     * @param  Stripe  $stripe  Stripe API client.
     * @return RedirectResponse
     */
    public function update(Request $request, Stripe $stripe): RedirectResponse
    {
        $input = $request->only(['secret_key', 'webhook_secret']);
        unset($request['secret_key'], $request['webhook_secret']);
        $data = validator($input, [
            'secret_key' => ['nullable', 'string', 'regex:/\Ask_(?:test|live)_[A-Za-z0-9]+\z/'],
            'webhook_secret' => ['nullable', 'string', 'regex:/\Awhsec_[A-Za-z0-9]+\z/'],
        ])->validate();
        $integration = Integration::firstOrNew(['provider' => 'stripe']);
        $credentials = $integration->credentials ?? [];
        $candidate = $data['secret_key'] ?? null;
        $current = $credentials['secret_key'] ?? null;
        if (filled($candidate) && (! is_string($current) || ! hash_equals($current, $candidate))) {
            $billingAccount = PortalBillingAccount::orderBy('id')->first();
            if ($billingAccount && ((is_string($current) && str_starts_with($current, 'sk_live_') !== str_starts_with($candidate, 'sk_live_'))
                || ! $stripe->confirmsCustomer($candidate, $billingAccount->stripe_customer_id))) {
                return back()->withErrors(['secret_key' => 'The new key could not be verified against an existing billing account. Stripe accounts and test/live modes cannot be switched while billing accounts exist.']);
            }
        }
        foreach (['secret_key', 'webhook_secret'] as $name) {
            if (filled($data[$name] ?? null)) {
                $credentials[$name] = $data[$name];
            }
        }
        if (empty($credentials['secret_key']) || empty($credentials['webhook_secret'])) {
            return back()->withErrors(['stripe' => 'Provide both the Stripe secret key and webhook signing secret.']);
        }
        $integration->fill(['enabled' => true, 'credentials' => $credentials, 'settings' => ['connected' => true]])->saveOrFail();

        return back()->with('status', 'Stripe credentials saved. Configure the webhook endpoint before accepting purchases.');
    }
}
