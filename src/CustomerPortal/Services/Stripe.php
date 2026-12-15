<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use MM\Aeris\CustomerPortal\Exceptions\InvalidStripeEvent;
use MM\Aeris\Integrations\Models\Integration;
use RuntimeException;

class Stripe
{
    /**
     * Read encrypted credentials without exposing them in status or logs.
     *
     * @param  bool  $requireEnabled  Require the integration for new purchases.
     * @return array<string, string> Server-only credentials.
     */
    public function credentials(bool $requireEnabled = true): array
    {
        $integration = Integration::where('provider', 'stripe')->first();
        $credentials = $integration?->credentials ?? [];
        if (($requireEnabled && ! $integration?->enabled)
            || ! is_string($credentials['secret_key'] ?? null) || ! preg_match('/\Ask_(?:test|live)_[A-Za-z0-9]+\z/', $credentials['secret_key'])
            || ! is_string($credentials['webhook_secret'] ?? null) || ! preg_match('/\Awhsec_[A-Za-z0-9]+\z/', $credentials['webhook_secret'])) {
            throw new RuntimeException('Stripe is not configured.');
        }

        return $credentials;
    }

    /**
     * Report whether usable Stripe credentials are saved and enabled.
     *
     * @return bool
     */
    public function configured(): bool
    {
        try {
            $this->credentials();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Verify Stripe's timestamped v1 HMAC over the exact request bytes.
     *
     * @param  string  $payload  Unmodified request body.
     * @param  string  $header  Stripe-Signature header.
     * @return array<string, mixed> Verified event.
     */
    public function verify(string $payload, string $header): array
    {
        if (strlen($payload) > 1048576 || strlen($header) > 4096) {
            throw new InvalidStripeEvent('Invalid Stripe signature.');
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);
            if ($key === 't' && $timestamp === null && is_string($value) && preg_match('/\A[0-9]{1,12}\z/', $value)) {
                $timestamp = (int) $value;
            } elseif ($key === 't') {
                throw new InvalidStripeEvent('Invalid Stripe signature.');
            } elseif ($key === 'v1' && is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value)) {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || abs(time() - $timestamp) > 300 || $signatures === []) {
            throw new InvalidStripeEvent('Invalid Stripe signature.');
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $this->credentials(false)['webhook_secret']);
        if (! collect($signatures)->contains(fn ($signature) => hash_equals($expected, $signature))) {
            throw new InvalidStripeEvent('Invalid Stripe signature.');
        }
        $event = json_decode($payload, true);
        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! preg_match('/\Aevt_[A-Za-z0-9]+\z/', $event['id'])
            || ! is_string($event['type'] ?? null) || ! is_array($event['data']['object'] ?? null)
            || ! is_bool($event['livemode'] ?? null)) {
            throw new InvalidStripeEvent('Invalid Stripe event.');
        }

        return $event;
    }

    /**
     * Verify a candidate key can retrieve an existing organization's customer.
     *
     * @param  string  $key  Candidate Stripe secret key.
     * @param  string  $customer  Existing Stripe customer ID.
     * @return bool Whether Stripe confirmed the customer in the candidate realm.
     */
    public function confirmsCustomer(#[\SensitiveParameter] string $key, string $customer): bool
    {
        if (! preg_match('/\Ask_(?:test|live)_[A-Za-z0-9]+\z/', $key)
            || ! preg_match('/\Acus_[A-Za-z0-9]+\z/', $customer)) {
            return false;
        }
        try {
            $response = Http::acceptJson()->withToken($key)->timeout(20)->withoutRedirecting()
                ->get('https://api.stripe.com/v1/customers/'.$customer);
        } catch (ConnectionException) {
            return false;
        }
        $result = $response->json();

        return $response->successful() && is_array($result)
            && ($result['object'] ?? null) === 'customer' && ($result['id'] ?? null) === $customer
            && ($result['livemode'] ?? null) === str_starts_with($key, 'sk_live_')
            && ($result['deleted'] ?? false) === false;
    }

    /**
     * Call a fixed Stripe API path without forwarding provider errors or secrets.
     *
     * @param  string  $method  GET or POST.
     * @param  string  $path  Fixed API path.
     * @param  array<string, mixed>  $data  Request fields.
     * @param  string|null  $idempotencyKey  Stable mutation key.
     * @param  bool  $requireEnabled  Require enabled configuration.
     * @return array<string, mixed> Decoded provider response.
     */
    public function request(string $method, string $path, #[\SensitiveParameter] array $data = [], ?string $idempotencyKey = null, bool $requireEnabled = true): array
    {
        if (! in_array($method, ['GET', 'POST'], true) || ! preg_match('#\A/(?:customers|checkout/sessions|billing_portal/sessions|invoices|subscriptions|products|prices)(?:/[A-Za-z0-9_]+(?:/expire)?)?\z#', $path)) {
            throw new RuntimeException('Invalid Stripe operation.');
        }
        $client = Http::acceptJson()->withToken($this->credentials($requireEnabled)['secret_key'])->asForm()->timeout(20)->withoutRedirecting();
        if ($idempotencyKey !== null) {
            $client = $client->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }
        try {
            $response = $method === 'GET' ? $client->get('https://api.stripe.com/v1'.$path, $data)
                : $client->post('https://api.stripe.com/v1'.$path, $data);
        } catch (ConnectionException) {
            StripeLog::request($method, $path, null, null, 'connection failed');

            throw new RuntimeException('Stripe could not be reached. The operation may need reconciliation.');
        }
        $error = is_array($response->json('error')) ? $response->json('error') : [];
        StripeLog::request($method, $path, $response->status(), $response->header('Request-Id') ?: null,
            is_string($error['message'] ?? null) ? trim(($error['code'] ?? '').' '.$error['message']) : null);
        if (! $response->successful() || ! is_array($response->json())) {
            throw new StripeRequestFailed('Stripe did not confirm the operation. Check payment status before retrying.', $response->status(),
                is_string($error['code'] ?? null) ? $error['code'] : null, is_string($error['message'] ?? null) ? $error['message'] : null);
        }
        if ($method === 'GET' && $path === '/invoices') {
            $body = json_decode($response->body());
            if (! is_object($body) || ! is_array($body->data ?? null)) {
                throw new RuntimeException('Invalid invoice response.');
            }
        }

        return $response->json();
    }

    /**
     * Accept only HTTPS provider-hosted Checkout and Billing Portal links.
     *
     * @param  mixed  $value  Untrusted provider URL.
     * @param  string  $host  Expected Stripe host.
     * @return string Verified URL.
     */
    public function hostedUrl(mixed $value, string $host): string
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false
            || parse_url($value, PHP_URL_SCHEME) !== 'https' || parse_url($value, PHP_URL_HOST) !== $host
            || parse_url($value, PHP_URL_USER) !== null || parse_url($value, PHP_URL_PASS) !== null
            || parse_url($value, PHP_URL_PORT) !== null) {
            throw new RuntimeException('Stripe returned an invalid hosted URL.');
        }

        return $value;
    }
}
