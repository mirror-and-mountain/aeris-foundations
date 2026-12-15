<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Str;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use RuntimeException;

class StripePlanCatalog
{
    private const PERIODS = ['monthly' => 'month', 'yearly' => 'year'];

    /**
     * Whether Stripe is configured and enabled so plans can be published.
     *
     * @return bool
     */
    public function available(): bool
    {
        try {
            app(Stripe::class)->credentials();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Whether the configured Stripe key is a live-mode key.
     *
     * @return bool
     */
    public function isLive(): bool
    {
        return str_starts_with(app(Stripe::class)->credentials()['secret_key'], 'sk_live_');
    }

    /**
     * Whether a plan is linked to Stripe in the configured mode.
     *
     * @param  PortalPlan  $plan  Catalogue plan.
     * @return bool
     */
    public function linked(PortalPlan $plan): bool
    {
        try {
            return $plan->stripe_product_id !== null && $plan->stripe_livemode === $this->isLive();
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Create or update the plan's Stripe product and recurring prices for the given terms.
     *
     * Prices are immutable in Stripe, so a changed amount or currency creates a new price; replaced prices are archived
     * only after every new price exists, so a failed change leaves the stored prices active.
     *
     * @param  PortalPlan  $plan  Saved plan carrying its previous Stripe links.
     * @param  array<string, mixed>  $terms  New name, currency, prices, environments and included domains.
     * @param  bool  $verify  Re-read stored prices to repair links changed in Stripe.
     * @return array<string, mixed> Stripe link columns to store on the plan.
     */
    public function sync(PortalPlan $plan, array $terms, bool $verify = false): array
    {
        $stripe = app(Stripe::class);
        $live = $this->isLive();
        $sameMode = $plan->stripe_product_id !== null && $plan->stripe_livemode === $live;
        $product = $sameMode ? $this->updateProduct($stripe, $plan, $terms, $live) : null;
        $product ??= $this->createProduct($stripe, $plan, $terms, $live);
        $fields = ['stripe_product_id' => $product, 'stripe_livemode' => $live, 'stripe_synced_at' => now()];
        $replaced = [];
        foreach (self::PERIODS as $period => $interval) {
            $column = 'stripe_'.$period.'_price_id';
            $previous = $sameMode && $product === $plan->stripe_product_id ? $plan->{$column} : null;
            $amount = filled($terms[$period.'_price'] ?? null) ? (int) $terms[$period.'_price'] : null;
            $currency = strtolower($terms['currency']);
            $unchanged = $previous !== null && $amount === $plan->getOriginal($period.'_price')
                && strtoupper($terms['currency']) === $plan->getOriginal('currency');
            if ($unchanged && (! $verify || $this->priceMatches($stripe, $previous, $product, $amount, $currency, $interval, $live))) {
                $fields[$column] = $previous;

                continue;
            }
            $fields[$column] = is_int($amount) ? $this->createPrice($stripe, $plan, $product, $period, $amount, $currency, $live) : null;
            if ($previous !== null) {
                $replaced[] = $previous;
            }
        }
        foreach ($replaced as $previous) {
            $this->archivePrice($stripe, $previous);
        }

        return $fields;
    }

    /**
     * Mark an archived plan's product inactive so Stripe no longer offers it.
     *
     * @param  PortalPlan  $plan  Plan being archived.
     * @return void
     */
    public function archive(PortalPlan $plan): void
    {
        if (! $this->linked($plan)) {
            return;
        }
        try {
            app(Stripe::class)->request('POST', '/products/'.$plan->stripe_product_id, ['active' => 'false']);
        } catch (StripeRequestFailed $exception) {
            if ($exception->status !== 404) {
                throw $exception;
            }
        }
    }

    /**
     * Build the subscription line for a request: the plan's catalogue price when the recorded terms match it,
     * otherwise an inline price on the plan's product so the agreed amount still bills under the plan.
     *
     * @param  PortalSiteRequest  $request  Request with immutable terms.
     * @return array<string, mixed>|null Stripe line item, or null when the plan is not linked in this mode.
     */
    public function lineItem(PortalSiteRequest $request): ?array
    {
        $plan = PortalPlan::find($request->portal_plan_id);
        if (! $plan || $plan->archived_at !== null || ! $this->linked($plan)) {
            return null;
        }
        $terms = $request->plan_snapshot;
        $period = $terms['period'] ?? null;
        if (! isset(self::PERIODS[$period]) || ! is_int($terms['price'] ?? null) || ! is_string($terms['currency'] ?? null)) {
            throw new RuntimeException('The recorded request billing terms are invalid.');
        }
        $price = $plan->{'stripe_'.$period.'_price_id'};
        if ($price !== null && $plan->{$period.'_price'} === $terms['price'] && $plan->currency === strtoupper($terms['currency'])) {
            return ['price' => $price];
        }

        return ['price_data' => ['currency' => strtolower($terms['currency']), 'unit_amount' => $terms['price'],
            'recurring' => ['interval' => self::PERIODS[$period]], 'product' => $plan->stripe_product_id]];
    }

    /**
     * Describe included environment sizes and domains for the Stripe product.
     *
     * @param  array<string, mixed>  $terms  Plan terms.
     * @return string
     */
    public function description(array $terms): string
    {
        $parts = [];
        foreach ($terms['environments'] ?? [] as $environment => $id) {
            try {
                $name = EnvironmentSizes::find($environment, $id)['name'];
            } catch (\Throwable) {
                $name = (string) $id;
            }
            $parts[] = ucfirst($environment).': '.$name
                .(in_array($environment, $terms['included_domains'] ?? [], true) ? ' with custom domain' : '');
        }

        return mb_substr(implode(', ', $parts), 0, 500);
    }

    /**
     * Update the linked product, returning null when Stripe no longer has it.
     *
     * @param  Stripe  $stripe  Stripe client.
     * @param  PortalPlan  $plan  Linked plan.
     * @param  array<string, mixed>  $terms  New terms.
     * @param  bool  $live  Expected mode.
     * @return string|null Product identifier.
     */
    private function updateProduct(Stripe $stripe, PortalPlan $plan, array $terms, bool $live): ?string
    {
        try {
            $product = $stripe->request('POST', '/products/'.$plan->stripe_product_id, $this->productFields($plan, $terms));
        } catch (StripeRequestFailed $exception) {
            if ($exception->status === 404) {
                return null;
            }
            throw $exception;
        }
        $this->assertProduct($product, $plan, $live);

        return $product['id'];
    }

    /**
     * Create the plan's Stripe product.
     *
     * @param  Stripe  $stripe  Stripe client.
     * @param  PortalPlan  $plan  Saved plan.
     * @param  array<string, mixed>  $terms  Plan terms.
     * @param  bool  $live  Expected mode.
     * @return string Product identifier.
     */
    private function createProduct(Stripe $stripe, PortalPlan $plan, array $terms, bool $live): string
    {
        $product = $stripe->request('POST', '/products', $this->productFields($plan, $terms), 'aeris-plan-product-'.$plan->id.'-'.Str::uuid());
        $this->assertProduct($product, $plan, $live);

        return $product['id'];
    }

    /**
     * Product name, description, status and Aeris identity.
     *
     * @param  PortalPlan  $plan  Saved plan.
     * @param  array<string, mixed>  $terms  Plan terms.
     * @return array<string, mixed>
     */
    private function productFields(PortalPlan $plan, array $terms): array
    {
        $fields = ['name' => mb_substr($terms['name'], 0, 250), 'active' => 'true',
            'metadata' => ['aeris_plan_id' => (string) $plan->id]];
        $description = $this->description($terms);
        if ($description !== '') {
            $fields['description'] = $description;
        }

        return $fields;
    }

    /**
     * Confirm Stripe returned this plan's product in the expected mode.
     *
     * @param  array<string, mixed>  $product  Stripe product.
     * @param  PortalPlan  $plan  Expected plan.
     * @param  bool  $live  Expected mode.
     * @return void
     */
    private function assertProduct(array $product, PortalPlan $plan, bool $live): void
    {
        if (! is_string($product['id'] ?? null) || ! preg_match('/\Aprod_[A-Za-z0-9]+\z/', $product['id'])
            || ($product['metadata']['aeris_plan_id'] ?? null) !== (string) $plan->id
            || ($product['livemode'] ?? null) !== $live) {
            throw new RuntimeException('Stripe product ownership could not be confirmed.');
        }
    }

    /**
     * Create a recurring price for one billing period.
     *
     * @param  Stripe  $stripe  Stripe client.
     * @param  PortalPlan  $plan  Saved plan.
     * @param  string  $product  Product identifier.
     * @param  string  $period  monthly or yearly.
     * @param  int  $amount  Minor-unit amount.
     * @param  string  $currency  Lowercase ISO currency.
     * @param  bool  $live  Expected mode.
     * @return string Price identifier.
     */
    private function createPrice(Stripe $stripe, PortalPlan $plan, string $product, string $period, int $amount, string $currency, bool $live): string
    {
        $interval = self::PERIODS[$period];
        $price = $stripe->request('POST', '/prices', ['product' => $product, 'unit_amount' => $amount, 'currency' => $currency,
            'recurring' => ['interval' => $interval], 'nickname' => ucfirst($period),
            'metadata' => ['aeris_plan_id' => (string) $plan->id, 'aeris_period' => $period]],
            'aeris-plan-price-'.$plan->id.'-'.Str::uuid());
        if (! is_string($price['id'] ?? null) || ! preg_match('/\Aprice_[A-Za-z0-9]+\z/', $price['id'])
            || ! $this->priceFields($price, $product, $amount, $currency, $interval, $live)) {
            throw new RuntimeException('Stripe returned an invalid plan price.');
        }

        return $price['id'];
    }

    /**
     * Read a stored price and check it is still active with the expected terms.
     *
     * @param  Stripe  $stripe  Stripe client.
     * @param  string  $id  Price identifier.
     * @param  string  $product  Product identifier.
     * @param  int  $amount  Minor-unit amount.
     * @param  string  $currency  Lowercase ISO currency.
     * @param  string  $interval  month or year.
     * @param  bool  $live  Expected mode.
     * @return bool
     */
    private function priceMatches(Stripe $stripe, string $id, string $product, int $amount, string $currency, string $interval, bool $live): bool
    {
        try {
            return $this->priceFields($stripe->request('GET', '/prices/'.$id), $product, $amount, $currency, $interval, $live);
        } catch (StripeRequestFailed $exception) {
            if ($exception->status === 404) {
                return false;
            }
            throw $exception;
        }
    }

    /**
     * Compare a Stripe price with expected terms.
     *
     * @param  array<string, mixed>  $price  Stripe price.
     * @param  string  $product  Product identifier.
     * @param  int  $amount  Minor-unit amount.
     * @param  string  $currency  Lowercase ISO currency.
     * @param  string  $interval  month or year.
     * @param  bool  $live  Expected mode.
     * @return bool
     */
    private function priceFields(array $price, string $product, int $amount, string $currency, string $interval, bool $live): bool
    {
        return ($price['active'] ?? null) === true && ($price['product'] ?? null) === $product
            && ($price['unit_amount'] ?? null) === $amount && ($price['currency'] ?? null) === $currency
            && ($price['recurring']['interval'] ?? null) === $interval && ($price['livemode'] ?? null) === $live;
    }

    /**
     * Archive a replaced price; existing subscriptions keep billing on it.
     *
     * @param  Stripe  $stripe  Stripe client.
     * @param  string  $id  Price identifier.
     * @return void
     */
    private function archivePrice(Stripe $stripe, string $id): void
    {
        try {
            $stripe->request('POST', '/prices/'.$id, ['active' => 'false']);
        } catch (StripeRequestFailed $exception) {
            if ($exception->status !== 404) {
                throw $exception;
            }
        }
    }
}
