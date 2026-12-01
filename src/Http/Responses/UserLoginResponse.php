<?php

namespace MM\Aeris\Http\Responses;

use Laravel\Fortify\Contracts\LoginResponse;

class UserLoginResponse implements LoginResponse
{
    /**
     * Redirect a user to their own dashboard rather than a management destination.
     *
     * @param  mixed  $request
     * @return mixed
     */
    public function toResponse($request)
    {
        return $request->wantsJson()
            ? response()->json(['two_factor' => false])
            : redirect()->route('user.home');
    }
}
