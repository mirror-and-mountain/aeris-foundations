<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Http\Controllers\Controller;

class CustomerAccountController extends Controller
{
    /**
     * Show only the current customer's account.
     *
     * @param  Request  $request  Customer session.
     * @return View
     */
    public function show(Request $request): View
    {
        return view('aeris::customer.account', ['customer' => $request->user('customer')]);
    }

    /**
     * Update the account name without changing its verified email.
     *
     * @param  Request  $request  Profile input.
     * @return RedirectResponse
     */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $request->user('customer')->update($data);

        return back()->with('status', 'Account updated.');
    }

    /**
     * Change the password and revoke other customer sessions.
     *
     * @param  Request  $request  Current and new passwords.
     * @return RedirectResponse
     */
    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate(['current_password' => ['required', 'string', 'max:256'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed']]);
        $customer = DB::transaction(function () use ($request, $data) {
            $current = PortalUser::whereKey($request->user('customer')->id)->lockForUpdate()->firstOrFail();
            if (! Hash::check($data['current_password'], $current->password)) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            $current->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->saveOrFail();

            return $current;
        });
        auth('customer')->setUser($customer);
        $request->session()->regenerate();
        $request->session()->put('customer_password_version', hash_hmac('sha256', $customer->password, config('app.key')));

        return back()->with('status', 'Password changed.');
    }
}
