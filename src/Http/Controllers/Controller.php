<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Redirect with a confirmed mutation result.
     *
     * @param  Request  $request  The browser request.
     * @param  string  $message  The confirmed operation result.
     * @param  string|null  $url  The browser redirect, or the previous page.
     * @return RedirectResponse
     */
    protected function mutationSuccess(Request $request, string $message, ?string $url = null): RedirectResponse
    {
        return ($url === null ? back() : redirect()->to($url))->with('status', $message);
    }

    /**
     * Redirect with actionable errors for an uncertain or rejected operation.
     *
     * @param  Request  $request  The browser request.
     * @param  array<string, string>  $errors  The actionable error messages.
     * @param  string|null  $url  The browser error destination.
     * @return RedirectResponse
     */
    protected function mutationError(Request $request, array $errors, ?string $url = null): RedirectResponse
    {
        return ($url === null ? back() : redirect()->to($url))->withErrors($errors);
    }
}
