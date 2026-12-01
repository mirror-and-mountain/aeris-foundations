<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\Services\CloudflareStatus;
use RuntimeException;

class CloudflareStatusController extends Controller
{
    /**
     * Display the optional, read-only Cloudflare diagnostics.
     *
     * @return View
     */
    public function show(): View
    {
        return view('aeris::settings.cloudflare');
    }

    /**
     * Check a configured Cloudflare resource without modifying it.
     *
     * @param  Request  $request
     * @param  CloudflareStatus  $cloudflare
     * @return View
     */
    public function check(Request $request, CloudflareStatus $cloudflare): View
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['hostname', 'tunnel'])],
            'id' => ['required', 'uuid'],
        ]);
        try {
            $result = $data['type'] === 'hostname' ? $cloudflare->hostname($data['id']) : $cloudflare->tunnel($data['id']);
        } catch (RuntimeException $exception) {
            return view('aeris::settings.cloudflare', ['error' => $exception->getMessage()]);
        }

        return view('aeris::settings.cloudflare', ['result' => $result, 'type' => $data['type']]);
    }
}
