<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalSshKey;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEditorAccess;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Exceptions\WorkerRejected;
use RuntimeException;
use Throwable;

class CustomerSsh
{
    /**
     * Parse public-key input without ever flashing a pasted private key.
     *
     * @param  Request  $request  Pasted or uploaded public keys.
     * @param  bool  $allowEmpty  Permit removing the caller's keys.
     * @return array<int, string> Normalized public keys.
     */
    public function keys(Request $request, bool $allowEmpty = false): array
    {
        $input = ['public_keys' => $request->input('public_keys'), 'public_key_files' => $request->file('public_key_files')];
        unset($request['public_keys']);
        validator($input, [
            'public_keys' => ['nullable', 'string', 'max:262144'],
            'public_key_files' => ['nullable', 'array', 'max:32'],
            'public_key_files.*' => ['required', 'file', 'max:8'],
        ])->validate();
        $keys = array_values(array_filter(preg_split('/\r?\n/', trim($input['public_keys'] ?? '')), fn ($line) => trim($line) !== ''));
        foreach ($input['public_key_files'] ?? [] as $file) {
            $keys[] = trim($file->get());
        }
        $keys = array_values(array_unique(array_map('trim', $keys)));
        if (count($keys) > 32 || (! $allowEmpty && $keys === [])) {
            throw ValidationException::withMessages(['public_keys' => 'Provide between 1 and 32 SSH public keys.']);
        }
        foreach ($keys as $key) {
            if (strlen($key) > 8192 || ! preg_match('/\A(?:ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)) [A-Za-z0-9+\/]+={0,2}(?: [^\r\n]*)?\z/', $key)) {
                throw ValidationException::withMessages(['public_keys' => 'Enter valid SSH public keys only; never paste a private key.']);
            }
        }

        return $keys;
    }

    /**
     * Aggregate independently owned keys for the current authorization state.
     *
     * @param  SiteEnvironment  $environment  Locked environment.
     * @return array<int, string> Distinct operator and currently authorized customer keys.
     */
    public function aggregate(SiteEnvironment $environment): array
    {
        $site = $environment->site;
        $keys = $environment->ssh_public_keys ?? [];
        if ($site->organization_id && $site->organization?->allow_customer_ssh && PortalSetting::current()->customer_portals_enabled) {
            $members = PortalMembership::where('organization_id', $site->organization_id)->with('sites')->get()->keyBy('portal_user_id');
            foreach (PortalSshKey::where('site_environment_id', $environment->id)->get() as $record) {
                $member = $members->get($record->portal_user_id);
                if ($member && ($member->role === 'owner' || ($member->role === 'site_admin' && $member->sites->contains('id', $site->id)))) {
                    $keys = array_merge($keys, $record->public_keys);
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Save one principal's keys under the same lock used for revocation.
     *
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @param  array<int, string>  $keys  Validated public keys.
     * @param  int|null  $customerId  Customer identity, or null for operator keys.
     * @return void
     */
    public function save(SiteEnvironment $environment, array $keys, ?int $customerId = null): void
    {
        DB::transaction(function () use ($environment, $keys, $customerId): void {
            $site = $environment->site;
            $org = $site->organization_id ? Models::organization()::whereKey($site->organization_id)->lockForUpdate()->firstOrFail() : null;
            $current = SiteEnvironment::with('site.organization')->whereKey($environment->id)->lockForUpdate()->firstOrFail();
            abort_if($current->ssh_shutdown_pending && $keys !== [], 409, 'SSH shutdown must be confirmed before enabling access.');
            if ($customerId !== null) {
                abort_unless(PortalSetting::current()->customer_portals_enabled && $org?->allow_customer_ssh && $this->customerAllowed($current, $customerId), 403);
                PortalSshKey::updateOrCreate(['site_environment_id' => $current->id, 'portal_user_id' => $customerId], ['public_keys' => $keys]);
            } else {
                $current->forceFill(['ssh_public_keys' => $keys]);
            }
            if (count($this->aggregate($current)) > 32) {
                throw ValidationException::withMessages(['public_keys' => 'The combined operator and customer SSH key limit is 32.']);
            }
            $current->forceFill(['ssh_reconcile_pending' => true, 'ssh_reconcile_error' => 'SSH access reconciliation is pending.',
                'ssh_reconcile_attempts' => 0, 'ssh_reconcile_retry_at' => null])->saveOrFail();
        });
    }

    /**
     * Recheck a customer's site scope while the owning organization is locked.
     *
     * @param  SiteEnvironment  $environment  Environment.
     * @param  int  $customerId  Customer identity.
     * @return bool Whether the customer may manage SSH on this site.
     */
    private function customerAllowed(SiteEnvironment $environment, int $customerId): bool
    {
        $member = PortalMembership::where('organization_id', $environment->site->organization_id)
            ->where('portal_user_id', $customerId)->first();

        return $member && ($member->role === 'owner'
            || ($member->role === 'site_admin' && $member->sites()->where('sites.id', $environment->site_id)->exists()));
    }

    /**
     * Reconcile active SSH without reopening an idle-expired session.
     *
     * @param  int  $environmentId  Environment identifier.
     * @param  bool  $enable  Explicitly enable SSH after saving keys.
     * @param  int|null  $customerId  Reauthorize this customer before explicitly enabling.
     * @return bool Whether the worker confirmed the desired state.
     */
    public function reconcile(int $environmentId, bool $enable = false, ?int $customerId = null): bool
    {
        $snapshot = SiteEnvironment::with('site')->find($environmentId);
        if (! $snapshot) {
            return true;
        }

        return DB::transaction(function () use ($snapshot, $enable, $customerId): bool {
            if ($snapshot->site->organization_id) {
                Models::organization()::whereKey($snapshot->site->organization_id)->lockForUpdate()->firstOrFail();
            }
            $environment = SiteEnvironment::with('site.organization')->whereKey($snapshot->id)->lockForUpdate()->firstOrFail();
            try {
                if ($enable && $customerId !== null && (! PortalSetting::current()->customer_portals_enabled || ! $environment->site->organization?->allow_customer_ssh
                    || ! $this->customerAllowed($environment, $customerId))) {
                    $enable = false;
                }
                $keys = $this->aggregate($environment);
                if (count($keys) > 32) {
                    throw new RuntimeException('The combined public key limit is exceeded.');
                }
                $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($environment);
                $application = $environment->site->hostedApplication();
                $status = $worker->developmentSSH($environment->worker_site_slug, $application);
                if ($status['interrupted']) {
                    $status = $worker->developmentSSH($environment->worker_site_slug, $application, 'disable');
                    if ($status['enabled']) {
                        throw new RuntimeException('Interrupted SSH access could not be closed.');
                    }
                }
                if ($environment->ssh_shutdown_pending) {
                    if ($status['enabled'] && $worker->developmentSSH($environment->worker_site_slug, $application, 'disable')['enabled']) {
                        throw new RuntimeException('SSH shutdown was not confirmed.');
                    }
                    $environment->ssh_shutdown_pending = false;
                } elseif ($status['enabled'] || $enable) {
                    if ($keys === []) {
                        $status = $worker->developmentSSH($environment->worker_site_slug, $application, 'disable');
                        if ($status['enabled']) {
                            throw new RuntimeException('SSH shutdown was not confirmed.');
                        }
                    } else {
                        if (! $status['available']) {
                            throw new RuntimeException('Native SSH is unavailable.');
                        }
                        if ($enable) {
                            $access = app(CloudflareEditorAccess::class);
                            if (! $access->enabled($environment)) {
                                throw new RuntimeException('Cloudflare SSH routing is unavailable.');
                            }
                            $access->ssh($environment, $status['hostname']);
                        }
                        $status = $worker->developmentSSH($environment->worker_site_slug, $application, 'enable', $keys);
                        if (! $status['enabled']) {
                            throw new RuntimeException('SSH key update was not confirmed.');
                        }
                    }
                }
                $environment->forceFill(['ssh_reconcile_pending' => false, 'ssh_reconcile_error' => null,
                    'ssh_reconcile_attempts' => 0, 'ssh_reconcile_retry_at' => null])->saveOrFail();

                return true;
            } catch (Throwable $exception) {
                CustomerFailureLog::record('ssh.reconcile', $exception, environmentId: $environment->id);
                $attempts = $environment->ssh_reconcile_attempts + 1;
                $environment->forceFill(['ssh_reconcile_pending' => true, 'ssh_reconcile_error' => $this->failureReason($exception),
                    'ssh_reconcile_attempts' => $attempts, 'ssh_reconcile_retry_at' => now()->addMinutes(self::retryDelay($attempts))])->saveOrFail();

                return false;
            }
        });
    }

    /**
     * Serialize operator shutdown with customer key updates and revocations.
     *
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @return bool Whether the worker confirmed shutdown.
     */
    public function disable(SiteEnvironment $environment): bool
    {
        return DB::transaction(function () use ($environment): bool {
            $site = $environment->site;
            if ($site->organization_id) {
                Models::organization()::whereKey($site->organization_id)->lockForUpdate()->firstOrFail();
            }
            $current = SiteEnvironment::whereKey($environment->id)->lockForUpdate()->firstOrFail();
            try {
                $status = app(SiteEnvironmentOperations::class)->workerForIndividual($current)
                    ->developmentSSH($current->worker_site_slug, $site->hostedApplication(), 'disable');
                if ($status['enabled']) {
                    throw new RuntimeException('SSH shutdown was not confirmed.');
                }
                $current->forceFill(['ssh_reconcile_pending' => false, 'ssh_shutdown_pending' => false, 'ssh_reconcile_error' => null,
                    'ssh_reconcile_attempts' => 0, 'ssh_reconcile_retry_at' => null])->saveOrFail();

                return true;
            } catch (Throwable $exception) {
                CustomerFailureLog::record('ssh.shutdown', $exception, environmentId: $current->id);
                $current->forceFill(['ssh_reconcile_pending' => true, 'ssh_shutdown_pending' => true,
                    'ssh_reconcile_error' => 'SSH shutdown could not be confirmed. '.$this->failureReason($exception),
                    'ssh_reconcile_attempts' => 0, 'ssh_reconcile_retry_at' => null])->saveOrFail();

                return false;
            }
        });
    }

    /**
     * Schedule every environment with SSH keys after a membership or policy change.
     *
     * @param  string  $organization  Locked organization identifier.
     * @return array<int, int> Environment identifiers to reconcile after commit.
     */
    public function markOrganization(string $organization): array
    {
        $ids = SiteEnvironment::whereHas('site', fn ($query) => $query->where('organization_id', $organization))
            ->where(fn ($query) => $query->whereNotNull('ssh_public_keys')->orWhere('ssh_reconcile_pending', true)
                ->orWhereIn('id', PortalSshKey::select('site_environment_id')))
            ->pluck('id')->all();
        SiteEnvironment::whereIn('id', $ids)->update(['ssh_reconcile_pending' => true,
            'ssh_reconcile_error' => 'SSH access reconciliation is pending.', 'ssh_reconcile_attempts' => 0, 'ssh_reconcile_retry_at' => null]);

        return $ids;
    }

    /**
     * Remove keys that a changed membership can no longer use.
     *
     * @param  PortalMembership  $member  Locked membership.
     * @param  string|null  $role  New role or null when removing the member.
     * @param  array<int, string>  $siteIds  Remaining assigned site ULIDs.
     * @return void
     */
    public function pruneMember(PortalMembership $member, ?string $role, array $siteIds = []): void
    {
        if ($role === 'owner') {
            return;
        }
        $environments = SiteEnvironment::whereHas('site', fn ($query) => $query->where('organization_id', $member->organization_id));
        if ($role === 'site_admin') {
            $environments->whereNotIn('site_id', $siteIds);
        }
        PortalSshKey::where('portal_user_id', $member->portal_user_id)
            ->whereIn('site_environment_id', $environments->select('id'))->delete();
    }

    /**
     * Retry pending revocations without depending on the customer feature being enabled.
     *
     * @return void
     */
    public function retryPending(): void
    {
        $due = SiteEnvironment::where('ssh_reconcile_pending', true)
            ->where(fn ($query) => $query->whereNull('ssh_reconcile_retry_at')->orWhere('ssh_reconcile_retry_at', '<=', now()))
            ->orderBy('ssh_reconcile_retry_at')->limit(100)->pluck('id');
        foreach ($due as $id) {
            $this->reconcile($id);
        }
    }

    /**
     * Space out automatic retries so a persistent failure does not hammer the worker.
     *
     * @param  int  $attempts  Consecutive failed attempts.
     * @return int Minutes until the next automatic attempt.
     */
    public static function retryDelay(int $attempts): int
    {
        return min(5 * 2 ** max(0, min($attempts, 10) - 1), 360);
    }

    /**
     * Explain a failed SSH change in a sentence safe to show operators.
     *
     * @param  Throwable  $exception  Reconcile failure.
     * @return string Readable reason with the retry expectation.
     */
    private function failureReason(Throwable $exception): string
    {
        $reason = match (true) {
            $exception instanceof WorkerRejected && $exception->reason() !== null => $exception->reason(),
            $exception instanceof RuntimeException => $exception->getMessage(),
            default => 'The worker could not be reached.',
        };

        return mb_substr(rtrim($reason, '.').'. Access may still be active; Aeris will retry automatically.', 0, 500);
    }
}
