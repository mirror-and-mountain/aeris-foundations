<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\Http\Controllers\Controller;

class OperatorBillingController extends Controller
{
    /**
     * Inspect durable payment recovery even when customer-facing features are off.
     *
     * @param  int  $purchase  Purchase identifier.
     * @return View Operator-only recovery details.
     */
    public function show(int $purchase): View
    {
        return view('aeris::customer.operator-billing-recovery', [
            'purchase' => PortalPurchase::with(['siteRequest', 'organization'])->findOrFail($purchase),
        ]);
    }
}
