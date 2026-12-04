<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Mail\UserEmailVerificationMail;
use MM\Aeris\Models\User;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class UserEmailVerificationController extends Controller
{
    /**
     * Send a time-limited verification link to the current user's email address.
     *
     * @param  Request  $request
     * @return RedirectResponse
     */
    public function send(Request $request): RedirectResponse
    {
        $user = $request->user('web');
        if ($user->email_verified_at !== null) {
            return back()->with('status', Copy::text('messages.user-email-verification-controller.email-is-already-verified-1699b1b'));
        }
        if (! in_array(config('mail.mailers.'.config('mail.default').'.transport'), ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
            throw ValidationException::withMessages(['email' => Copy::text('messages.user-email-verification-controller.configure-a-non-logging-mail-delivery-transport-e5973ae')]);
        }
        $url = URL::temporarySignedRoute('user.verification.verify', now()->addHour(), [
            'user' => $user->id, 'hash' => sha1($user->email),
        ]);
        Mail::to($user->email)->send(new UserEmailVerificationMail($url));

        return back()->with('status', Copy::text('messages.user-email-verification-controller.verification-email-sent-sign-in-before-opening-dc85ffb'));
    }

    /**
     * Verify the address only for the signed-in user named in the signed link.
     *
     * @param  Request  $request
     * @param  int  $user
     * @param  string  $hash
     * @return RedirectResponse
     */
    public function verify(Request $request, int $user, string $hash): RedirectResponse
    {
        abort_unless($request->user('web')->id === $user, 403);
        $verified = DB::transaction(function () use ($user, $hash): User {
            $actor = Models::user()::query()->lockForUpdate()->findOrFail($user);
            abort_unless(hash_equals(sha1($actor->email), $hash), 403);
            if ($actor->email_verified_at === null) {
                $actor->forceFill(['email_verified_at' => now()])->saveOrFail();
            }

            return $actor;
        });
        Auth::guard('web')->setUser($verified);

        return redirect()->route('user.home')->with('status', Copy::text('messages.user-email-verification-controller.email-verified-9075189'));
    }
}
