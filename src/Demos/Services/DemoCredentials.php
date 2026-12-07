<?php

namespace MM\Aeris\Demos\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Demos\Exceptions\DemoCredentialsUnavailable;
use MM\Aeris\Demos\Models\DemoCredential;
use MM\Aeris\Sites\Support\SiteUrl;
use RuntimeException;

class DemoCredentials
{
    /**
     * Retain credentials privately until the owned demo is ready or provisioning times out.
     *
     * @param  string  $demoId  Immutable demo request UUID.
     * @param  ApiToken  $token  Portal-wide token with demo permission.
     * @param  array{username: string, password: string, url: string}  $credentials  Private one-time result.
     * @param  DateTimeInterface  $provisionBy  Bounded provisioning deadline.
     * @return void
     */
    public function reserve(string $demoId, ApiToken $token, #[\SensitiveParameter] array $credentials, DateTimeInterface $provisionBy): void
    {
        $provisionBy = CarbonImmutable::instance($provisionBy)->startOfSecond();
        if (! Str::isUuid($demoId) || $provisionBy <= now()
            || ! is_string($credentials['username'] ?? null) || trim($credentials['username']) === ''
            || strlen($credentials['username']) > 60 || preg_match('/[\x00\r\n]/', $credentials['username'])
            || ! is_string($credentials['password'] ?? null) || strlen($credentials['password']) < 12
            || strlen($credentials['password']) > 256 || preg_match('/[\x00\r\n]/', $credentials['password'])
            || ! is_string($credentials['url'] ?? null) || ! str_starts_with($credentials['url'], 'https://')
            || ! SiteUrl::valid($credentials['url'], 0)) {
            throw new RuntimeException('Invalid demo credential reservation.');
        }
        DB::transaction(function () use ($demoId, $token, $credentials, $provisionBy): void {
            $owner = ApiToken::query()->lockForUpdate()->findOrFail($token->id);
            abort_unless($owner->organization_id === null && $owner->allows('demos:write'), 403);
            DemoCredential::create([
                'demo_id' => $demoId,
                'api_token_id' => $owner->id,
                'ciphertext' => Crypt::encryptString(json_encode(array_intersect_key($credentials, array_flip(['username', 'password', 'url'])), JSON_THROW_ON_ERROR)),
                'expires_at' => $provisionBy,
            ]);
        });
    }

    /**
     * Make credentials claimable only after the worker confirms readiness and expiry.
     *
     * @param  string  $demoId  Original demo request UUID.
     * @param  DateTimeInterface  $expiresAt  Worker-confirmed ready expiry.
     * @return void
     */
    public function markReady(string $demoId, DateTimeInterface $expiresAt): void
    {
        $expiresAt = CarbonImmutable::instance($expiresAt)->startOfSecond();
        DB::transaction(function () use ($demoId, $expiresAt): void {
            $credential = DemoCredential::query()->lockForUpdate()->findOrFail($demoId);
            if ($credential->available_at !== null && $credential->expires_at->equalTo($expiresAt)) {
                return;
            }

            if ($credential->available_at !== null || $credential->ciphertext === null
                || ! $credential->expires_at->isFuture() || $expiresAt <= now()) {
                throw new RuntimeException('Demo credentials cannot be made available.');
            }
            $credential->update(['available_at' => now(), 'expires_at' => $expiresAt]);
        });
    }

    /**
     * Fence and retrieve the sole password-bearing worker submission.
     *
     * A caller must reconcile the worker operation rather than retry after this
     * transaction commits, even if the request outcome is unknown.
     *
     * @param  string  $demoId  Original demo request UUID.
     * @param  ApiToken  $token  Currently authorized owner.
     * @return array{username: string, password: string, url: string} Private submission credentials.
     */
    public function beginSubmission(string $demoId, ApiToken $token): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Demo credential submission requires an independent transaction.');
        }

        return DB::transaction(function () use ($demoId, $token): array {
            $owner = ApiToken::query()->lockForUpdate()->findOrFail($token->id);
            abort_unless($owner->organization_id === null && $owner->allows('demos:write'), 403);
            $credential = DemoCredential::query()->where('api_token_id', $owner->id)->lockForUpdate()->findOrFail($demoId);
            if ($credential->available_at !== null || $credential->ciphertext === null
                || $credential->submission_started_at !== null || ! $credential->expires_at->isFuture()) {
                throw new RuntimeException('Demo credential submission is unavailable or has already started.');
            }
            $data = $this->decrypt($credential);
            $updated = DemoCredential::query()->whereKey($demoId)->where('api_token_id', $owner->id)
                ->whereNotNull('ciphertext')->whereNull('submission_started_at')->update(['submission_started_at' => now()]);
            if ($updated !== 1) {
                throw new RuntimeException('Demo credential submission has already started.');
            }

            return $data;
        });
    }

    /**
     * Atomically consume credentials for their issuing portal-wide token.
     *
     * @param  string  $demoId  Original demo request UUID.
     * @param  ApiToken  $token  Currently authorized owner.
     * @return array{username: string, password: string, url: string} The one-time result.
     */
    public function claim(string $demoId, ApiToken $token): array
    {
        return DB::transaction(function () use ($demoId, $token): array {
            $owner = ApiToken::query()->lockForUpdate()->findOrFail($token->id);
            abort_unless($owner->organization_id === null && $owner->allows('demos:write'), 403);
            $credential = DemoCredential::query()->where('api_token_id', $owner->id)->lockForUpdate()->findOrFail($demoId);
            if ($credential->available_at === null || $credential->ciphertext === null
                || $credential->claimed_at !== null || ! $credential->expires_at->isFuture()) {
                throw new DemoCredentialsUnavailable('Demo credentials are unavailable or have already been claimed.');
            }
            $data = $this->decrypt($credential);
            $updated = DemoCredential::query()->whereKey($demoId)->where('api_token_id', $owner->id)
                ->whereNotNull('ciphertext')->whereNull('claimed_at')->update(['ciphertext' => null, 'claimed_at' => now()]);
            if ($updated !== 1) {
                throw new DemoCredentialsUnavailable('Demo credentials were already claimed.');
            }

            return $data;
        });
    }

    /**
     * Decode the validated private credential fields.
     *
     * @param  DemoCredential  $credential  Locked credential record.
     * @return array{username: string, password: string, url: string} Decrypted credentials.
     */
    private function decrypt(DemoCredential $credential): array
    {
        $data = json_decode(Crypt::decryptString($credential->ciphertext), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_string($data['username'] ?? null)
            || ! is_string($data['password'] ?? null) || ! is_string($data['url'] ?? null)) {
            throw new RuntimeException('Stored demo credentials are invalid.');
        }

        return ['username' => $data['username'], 'password' => $data['password'], 'url' => $data['url']];
    }

    /**
     * Remove encrypted credentials and tombstones after their deadline.
     *
     * @return int Number of expired records removed.
     */
    public function purgeExpired(): int
    {
        return DemoCredential::query()->where('expires_at', '<=', now())->delete();
    }
}
