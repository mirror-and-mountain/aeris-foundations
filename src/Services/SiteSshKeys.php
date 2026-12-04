<?php

namespace MM\Aeris\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteSshCredential;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Symfony\Component\Process\Process;

class SiteSshKeys
{
    /**
     * Prepare or rotate an encrypted identity before installing only its public key.
     *
     * @param  SiteEnvironment  $environment  The authorized environment.
     * @param  bool  $enable  Whether SSH should explicitly be enabled.
     * @param  bool  $rotate  Whether to request immediate rotation.
     * @param  string|null  $runId  The queued sync allowed to prepare its own identity.
     * @return SiteSshCredential The confirmed encrypted credential.
     */
    public function ensure(SiteEnvironment $environment, bool $enable = false, bool $rotate = false, ?string $runId = null): SiteSshCredential
    {
        try {
            return Cache::lock('site-automation:'.$environment->site_id, 240)->block(5, function () use ($environment, $enable, $rotate, $runId): SiteSshCredential {
                $environment = $environment->fresh();
                $operations = app(SiteEnvironmentOperations::class);
                $operations->assertIdle($environment);
                if (SiteSyncRun::where('site_id', $environment->site_id)->whereIn('state', ['queued', 'running', 'unknown'])
                    ->when($runId !== null, fn ($query) => $query->whereKeyNot($runId))->exists()) {
                    throw new RuntimeException(Copy::text('messages.site-ssh-keys.an-active-or-unresolved-sync-prevents-changing-bd69e76'));
                }
                $credential = SiteSshCredential::firstWhere('site_environment_id', $environment->id);
                if ($credential === null || ($credential->state === 'ready' && ($rotate || $credential->rotate_after?->isPast()))) {
                    [$private, $public, $fingerprint] = $this->generate();
                    $credential = SiteSshCredential::updateOrCreate(['site_environment_id' => $environment->id], [
                        'private_key' => $private, 'public_key' => $public, 'fingerprint' => $fingerprint,
                        'state' => 'pending', 'error' => null,
                    ]);
                } elseif ($credential->state === 'ready' && $credential->error === null && ! $enable) {
                    return $credential;
                }
                try {
                    $result = $operations->workerFor($environment)->configureSshAutomation($environment->worker_site_slug, $credential->public_key, $enable);
                    if (! hash_equals($credential->fingerprint, $result['automation_fingerprint']) || ($enable && ! $result['enabled'])) {
                        throw new RuntimeException(Copy::text('messages.site-ssh-keys.the-worker-did-not-confirm-the-expected-24628b0'));
                    }
                } catch (RuntimeException $exception) {
                    $credential->update(['error' => Copy::text('messages.site-ssh-keys.portal-key-installation-was-not-confirmed-retry-c864576')]);
                    throw $exception;
                }
                $credential->update(['state' => 'ready', 'error' => null,
                    'rotated_at' => $credential->state === 'pending' ? now() : $credential->rotated_at,
                    'rotate_after' => $credential->state === 'pending' ? now()->addDays(30) : $credential->rotate_after]);

                return $credential;
            });
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException(Copy::text('messages.site-ssh-keys.another-site-automation-operation-is-running-please-a40db76'), previous: $exception);
        }
    }

    /**
     * Generate an Ed25519 key through OpenSSH and remove plaintext working files.
     *
     * @return array{string, string, string} The private key, public key and public fingerprint.
     */
    private function generate(): array
    {
        $directory = storage_path('app/private/ssh-generation/'.Str::uuid());
        if (! mkdir($directory, 0700, true)) {
            throw new RuntimeException(Copy::text('messages.site-ssh-keys.cannot-create-a-private-ssh-key-generation-1b9fd56'));
        }
        $path = $directory.'/identity';
        try {
            $process = new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'aeris', '-f', $path]);
            $process->setTimeout(15);
            $process->mustRun();
            $private = file_get_contents($path);
            $public = file_get_contents($path.'.pub');
            if ($private === false || $public === false || ! str_contains($private, 'OPENSSH PRIVATE KEY')) {
                throw new RuntimeException(Copy::text('messages.site-ssh-keys.openssh-did-not-produce-the-expected-identity-1c2be8d'));
            }
            $public = trim($public);
            $parts = preg_split('/\s+/', $public);
            $blob = isset($parts[1]) ? base64_decode($parts[1], true) : false;
            if (($parts[0] ?? null) !== 'ssh-ed25519' || $blob === false) {
                throw new RuntimeException(Copy::text('messages.site-ssh-keys.openssh-returned-an-invalid-ed25519-public-key-b9ae552'));
            }

            return [$private, $public, 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=')];
        } finally {
            foreach ([$path, $path.'.pub'] as $file) {
                if (is_file($file) && ! unlink($file)) {
                    throw new RuntimeException(Copy::text('messages.site-ssh-keys.cannot-remove-a-private-ssh-generation-file-bb4980e'));
                }
            }
            if (! rmdir($directory)) {
                throw new RuntimeException(Copy::text('messages.site-ssh-keys.cannot-remove-the-private-ssh-generation-directory-4c235b8'));
            }
        }
    }
}
