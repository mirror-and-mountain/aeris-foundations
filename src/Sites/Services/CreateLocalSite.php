<?php

namespace MM\Aeris\Sites\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class CreateLocalSite
{
    /**
     * Validate and request a local site without persisting its administrator password.
     *
     * @param  array<string, mixed>  $input
     * @param  LocalSiteRegistry  $registry
     * @return Site The confirmed logical-site record.
     */
    public function create(array $input, LocalSiteRegistry $registry): Site
    {
        abort_unless(PortalSetting::current()->localSiteCreationEnabled(), 404);

        $gitTheme = ($input['theme_source'] ?? null) === 'git';
        if ($gitTheme) {
            unset($input['slug']);
        }
        if (! array_key_exists('auto_port', $input)) {
            $input['auto_port'] = blank($input['port'] ?? null);
        }
        $data = Validator::make($input, [
            'slug' => [Rule::requiredIf(! $gitTheme), 'string', 'regex:/^[a-z0-9][a-z0-9_-]{0,40}$/D'],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\\r\\n]/'],
            'auto_port' => ['required', 'boolean'],
            'port' => ['exclude_if:auto_port,true', 'required_if:auto_port,false', 'integer', 'between:1024,65535'],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\\r\\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\\r\\n]/'],
            'worker_connection_id' => ['required', 'integer', 'min:1', Rule::exists('worker_connections', 'id')],
            'reserve_all_environments' => ['sometimes', 'boolean'],
            'uptime_enabled' => ['sometimes', 'boolean'],
            'theme_source' => ['nullable', Rule::in(['composer', 'git'])],
            'theme_repository' => [
                Rule::requiredIf(($input['theme_source'] ?? null) === 'git'), 'prohibited_unless:theme_source,git', 'nullable', 'string', 'max:2048',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false
                        || preg_match('/[@%?#\\\\\s]/', $value)) {
                        $fail('Use a credential-free HTTPS repository URL without a query or fragment.');

                        return;
                    }
                    $parts = parse_url($value);
                    if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
                        || empty($parts['host']) || empty($parts['path']) || $parts['path'] === '/'
                        || isset($parts['user']) || isset($parts['port'])) {
                        $fail('Use a credential-free HTTPS repository URL without a query, fragment or port.');
                    }
                },
            ],
            'theme_ref' => ['nullable', 'prohibited_unless:theme_source,git', 'string', 'max:128',
                'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]*\z/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && (str_contains($value, '..') || str_contains($value, '//'))) {
                        $fail('Use a valid branch or tag name.');
                    }
                },
            ],
        ])->validate();
        if ($gitTheme) {
            $path = parse_url($data['theme_repository'], PHP_URL_PATH);
            $repositoryName = strtolower(basename(rtrim($path, '/')));
            $slug = str_ends_with($repositoryName, '.git') ? substr($repositoryName, 0, -4) : $repositoryName;
            if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
                throw ValidationException::withMessages(['theme_repository' => Copy::text('messages.sites.creation.local.the-repository-name-must-be-at-most')]);
            }
            $data['slug'] = $slug;
        }
        if (strlen($data['password']) > 256) {
            throw ValidationException::withMessages(['password' => Copy::text('messages.sites.creation.local.the-password-must-be-at-most-256')]);
        }
        $workerId = (int) $data['worker_connection_id'];
        $data['reserve_all_environments'] = (bool) ($data['reserve_all_environments'] ?? false);
        if ($data['reserve_all_environments']) {
            throw ValidationException::withMessages(['reserve_all_environments' => 'New sites cannot reserve resources for future environments.']);
        }
        $plan = ResourcePlans::fromInput($input, 'development');
        $allocation = $plan['development'];
        $routing = app(CloudflareRouting::class);
        if (Site::where('slug', $data['slug'])->exists()) {
            throw ValidationException::withMessages([$gitTheme ? 'theme_repository' : 'slug' => Copy::text('messages.sites.creation.local.that-theme-slug-is-already-assigned-to')]);
        }
        $status = ResourcePlans::status(AerisWorker::forConnection(WorkerConnection::findOrFail($workerId)));
        ResourcePlans::assertAdvertisedSize($status, $allocation, 'development');
        ResourcePlans::assertCapacity($status, $plan,
            states: ['development' => 'provisioning'], reserveAll: $data['reserve_all_environments']);
        try {
            $publicUrl = $routing->siteUrl($data['slug'], 'development', $workerId);
            if ($publicUrl !== null) {
                $routing->ensureWorkerTunnel($workerId);
            }
        } catch (RuntimeException $exception) {
            report($exception);
            throw ValidationException::withMessages(['worker' => $exception->getMessage()]);
        }
        [$connection, $reserved] = DB::connection()->transaction(function () use ($data, $workerId, $publicUrl, $routing, $allocation, $plan): array {
            $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
            if ($routing->siteUrl($data['slug'], 'development', $workerId) !== $publicUrl) {
                throw ValidationException::withMessages(['worker_connection_id' => Copy::text('pages.workers.routing.errors.policy-changed')]);
            }
            $site = Site::create(['slug' => $data['slug'], 'title' => $data['title'], 'resource_plan' => $plan,
                'reserve_all_environments' => $data['reserve_all_environments']]);
            $environment = $site->environments()->create([
                'name' => 'development', 'worker_site_slug' => $data['slug'],
                'worker_connection_id' => $workerId, 'status' => 'provisioning',
                'worker_claim_confirmed' => false,
                'pending_url' => $publicUrl,
                'resource_allocation' => $allocation,
            ]);
            app(EnvironmentUptime::class)->setEnabled($environment, (bool) ($data['uptime_enabled'] ?? false));
            if ($publicUrl !== null) {
                app(SiteEnvironmentOperations::class)->reserveAddress($environment, $publicUrl);
            }

            return [$connection, $site];
        });
        $worker = AerisWorker::forConnection($connection);
        try {
            $workerData = [
                'slug' => $data['slug'],
                'title' => $data['title'],
                'port' => (int) ($data['port'] ?? 0),
                'auto_port' => (bool) $data['auto_port'],
                'admin_user' => $data['admin_user'],
                'admin_email' => $data['admin_email'],
                'admin_password' => $data['password'],
                'resources' => $allocation,
                'resource_plan' => $plan,
                'reserve_all_environments' => $data['reserve_all_environments'],
            ];
            if ($publicUrl !== null) {
                $workerData += ['public_url' => $publicUrl, 'managed_ingress' => true];
            }
            if (($data['theme_source'] ?? 'composer') === 'git') {
                $workerData += [
                    'theme_source' => 'git',
                    'theme_repository' => $data['theme_repository'],
                    'theme_ref' => $data['theme_ref'] ?? '',
                ];
            }
            $site = $worker->createSite($workerData);
            $registry->sync($site, $workerId, $reserved->id);
        } catch (RuntimeException $exception) {
            report($exception);
            $reserved->rootEnvironment()->firstOrFail()->update([
                'status' => 'failed',
                'error' => Copy::text('messages.sites.creation.local.the-worker-request-failed-or-its-outcome'),
            ]);
            throw ValidationException::withMessages(['worker' => $exception->getMessage().' The site record was retained; check the worker before retrying.']);
        }
        if ($publicUrl !== null) {
            $environment = $reserved->rootEnvironment()->firstOrFail();
            $environment->update(['pending_url' => null]);
            try {
                $routing->publishSite($environment);
            } catch (RuntimeException $exception) {
                report($exception);
                throw ValidationException::withMessages(['worker' => Copy::text('messages.sites.creation.local.site-creation-was-accepted-but-cloudflare-routing')]);
            }
        }

        return $reserved->fresh();
    }
}
