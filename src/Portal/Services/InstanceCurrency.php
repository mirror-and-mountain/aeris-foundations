<?php

namespace MM\Aeris\Portal\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use MM\Aeris\Support\Copy;
use stdClass;

class InstanceCurrency
{
    /**
     * Read the instance setting, optionally serializing it with a checkout or edit.
     *
     * @param  bool  $lock  Whether the caller holds an enclosing transaction.
     * @return stdClass Currency and durable lock timestamp.
     */
    public function current(bool $lock = false): stdClass
    {
        if (! Schema::hasTable('instance_currency')) {
            abort(response(Copy::text('pages.instance-currency.migration-required'), 503)
                ->header('Content-Type', 'text/plain; charset=UTF-8'));
        }
        $query = DB::table('instance_currency')->where('id', 1);
        $setting = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($setting !== null, 503, Copy::text('pages.instance-currency.missing'));

        return $setting;
    }

    /**
     * Permanently lock the currency when a paid subscription is recorded.
     *
     * @return void
     */
    public function recordSale(): void
    {
        DB::transaction(function (): void {
            $setting = $this->current(true);
            if ($setting->locked_at === null) {
                DB::table('instance_currency')->where('id', 1)->update(['locked_at' => now()]);
            }
        });
    }

    /**
     * Change currency only when no sale or unresolved paid order can race with the change.
     *
     * @param  string  $currency  New three-letter currency code.
     * @param  string  $expected  Currency displayed when the form was loaded.
     * @return void
     */
    public function change(string $currency, string $expected): void
    {
        DB::transaction(function () use ($currency, $expected): void {
            $setting = $this->current(true);
            if ($setting->currency !== $expected) {
                throw ValidationException::withMessages(['currency' => Copy::text('pages.instance-currency.changed')]);
            }
            if ($setting->currency === $currency) {
                return;
            }
            if ($setting->locked_at !== null || ServiceSubscription::whereNotNull('stripe_subscription_id')->exists()
                || PortalPurchase::whereNotNull('payment_confirmed_at')->exists()) {
                throw ValidationException::withMessages(['currency' => Copy::text('pages.instance-currency.locked')]);
            }
            $pending = PortalPurchase::where(function ($query): void {
                $query->whereDoesntHave('siteRequest.subscription')
                    ->orWhereHas('siteRequest.subscription', fn ($billing) => $billing->where('payment_method', '!=', 'complimentary'));
            })
                ->where(function ($query): void {
                    $query->whereNotIn('state', ['released', 'unavailable', 'cancelled', 'superseded'])
                        ->orWhere(function ($query): void {
                            $query->whereNotNull('checkout_session_id')
                                ->whereNotExists(function ($events): void {
                                    $events->selectRaw('1')->from('portal_stripe_events')
                                        ->whereColumn('portal_stripe_events.checkout_session_id', 'portal_purchases.checkout_session_id')
                                        ->whereIn('portal_stripe_events.event_type', ['checkout.session.expired', 'checkout.session.async_payment_failed'])
                                        ->whereNotNull('portal_stripe_events.processed_at');
                                });
                        });
                })->exists();
            if ($pending) {
                throw ValidationException::withMessages(['currency' => Copy::text('pages.instance-currency.pending')]);
            }
            DB::table('instance_currency')->where('id', 1)->update(['currency' => $currency]);
        });
    }
}
