<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Http\Controllers\Controller;

class CustomerMfaPolicyController extends Controller
{
    /**
     * Update the MFA policy for an organization owned by the customer.
     *
     * @param  Request  $request  Authenticated customer request.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Owner authorization service.
     * @return RedirectResponse
     */
    public function update(Request $request, string $organization, CustomerAccess $access): RedirectResponse
    {
        $data = $request->validate([
            'require_customer_mfa' => ['required', 'boolean'],
            'current_password' => ['required', 'string'],
        ]);
        if (! Hash::check($data['current_password'], $request->user('customer')->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password was incorrect.']);
        }
        DB::transaction(function () use ($request, $organization, $access, $data): void {
            $org = $access->lockOwner($request, $organization);
            $org->forceFill(['require_customer_mfa' => (bool) $data['require_customer_mfa']])->saveOrFail();
        });

        return redirect()->route('customer.organizations.show', $organization)->with('status', 'Two-factor policy updated.');
    }
}
