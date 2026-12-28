<?php

namespace MM\Aeris\Workers\Services;

use FilesystemIterator;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Exceptions\WorkerBundleFailure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class WorkerBundle
{
    public const SOURCE = 'https://github.com/mirror-and-mountain/aeris-worker.git';

    private ?float $deadline = null;

    /**
     * Reject unsafe refs before passing a tag to Git.
     *
     * @param  string  $version  Requested version tag.
     * @return bool
     */
    public static function validVersion(string $version): bool
    {
        return strlen($version) <= 100 && preg_match('/\Av(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z]+(?:[.-][0-9A-Za-z]+)*)?\z/', $version) === 1;
    }

    /**
     * Validate an HTTPS origin usable for a certificate SAN.
     *
     * @param  string  $url  Reachable worker API origin.
     * @return bool
     */
    public static function validEndpoint(string $url): bool
    {
        if (! AerisWorker::validUrl($url)) {
            return false;
        }
        $parts = parse_url($url);
        $host = trim($parts['host'], '[]');

        return $parts['scheme'] === 'https'
            && in_array($parts['path'] ?? '', ['', '/'], true)
            && (($parts['port'] ?? 443) >= 1 && ($parts['port'] ?? 443) <= 65535)
            && (filter_var($host, FILTER_VALIDATE_IP) !== false || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false);
    }

    /**
     * Build and package a worker within a single 600-second process budget.
     *
     * @param  array{name: string, url: string, version: string, os: string, arch: string, unattended?: bool, runtime_version?: string, runtime_reference?: string}  $data  Validated public parameters; unattended requires non-interactive installer support.
     * @param  WorkerPrivateFiles  $files  Private job workspace.
     * @return array{archive: string, token: string, tls_identity: array<string, string>} Secret-bearing result, never logged.
     */
    public function build(array $data, WorkerPrivateFiles $files): array
    {
        $this->deadline = microtime(true) + 600;
        if (! self::validVersion($data['version']) || ! self::validEndpoint($data['url'])
            || ! in_array($data['os'], ['linux', 'darwin'], true) || ! in_array($data['arch'], ['amd64', 'arm64'], true)) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.invalid-worker-bundle-parameters'));
        }
        $source = $files->path.'/source';
        mkdir($source, 0700);
        $this->compile($source, $files, $data);
        $installer = $source.'/internal/cli/install.go';
        $supportsSizing = false;
        $supportsCapacityPolicy = false;
        $supportsCloudflared = false;
        $supportsUnattendedInstall = false;
        $supportsRuntimeDefault = false;
        if (! is_link($installer) && is_file($installer)) {
            $installerSource = file_get_contents($installer);
            if ($installerSource === false) {
                throw new WorkerBundleFailure('Could not read the selected worker installer to verify bundle compatibility.');
            }
            $supportsSizing = str_contains($installerSource, 'const bundleResourceSizingVersion = 1');
            $supportsCapacityPolicy = str_contains($installerSource, 'const bundleCapacityPolicyVersion = 1');
            $supportsUnattendedInstall = str_contains($installerSource, 'const bundleUnattendedInstallVersion = 1');
            $supportsRuntimeDefault = str_contains($installerSource, 'const bundleRuntimeDefaultVersion = 1');
            $supportsCloudflared = preg_match('/\bCloudflaredRequired\s+bool\s+`json:"cloudflared_required(?:,omitempty)?"`/', $installerSource) === 1
                && str_contains($installerSource, 'if bundle.CloudflaredRequired && !connectors.Available()');
        }
        if (isset($data['resource_defaults']) && ! $supportsSizing) {
            throw new WorkerBundleFailure('The selected worker version does not support bundle resource defaults. Select a newer worker release or omit host resources.');
        }
        if (isset($data['resource_defaults']) && ! $supportsCapacityPolicy
            && array_intersect(['max_environments', 'environment_type_limits', 'hosting_size_policy'], array_keys($data['resource_defaults']))) {
            throw new WorkerBundleFailure('The selected worker version does not support bundle capacity policies. Select a newer worker release.');
        }
        if (! $supportsCloudflared) {
            throw new WorkerBundleFailure('The selected worker version does not enforce the required cloudflared installation. Select a newer worker release.');
        }
        if (($data['unattended'] ?? false) === true && ! $supportsUnattendedInstall) {
            throw new WorkerBundleFailure('The selected worker version does not support unattended provisioning. Select a newer worker release.');
        }
        if (isset($data['runtime_version']) || isset($data['runtime_reference'])) {
            if (! self::validVersion($data['runtime_version'] ?? '')
                || ! is_string($data['runtime_reference'] ?? null)
                || preg_match('#\Aghcr\.io/mirror-and-mountain/aeris-worker-release@sha256:[a-f0-9]{64}\z#', $data['runtime_reference']) !== 1) {
                throw new WorkerBundleFailure('The selected runtime release is incomplete or invalid.');
            }
            if (! $supportsRuntimeDefault) {
                throw new WorkerBundleFailure('The selected worker version does not support provisioning runtime defaults. Select a newer worker release.');
            }
        }
        $bundle = $files->path.'/bundle';
        mkdir($bundle, 0700);
        mkdir($bundle.'/credentials', 0700);
        mkdir($bundle.'/deploy', 0700);
        foreach (['deploy', 'deploy/bundle', 'deploy/shared', 'deploy/apps'] as $directory) {
            if (is_link($source.'/'.$directory) || ! is_dir($source.'/'.$directory)) {
                throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.the-source-bundle-directories-must-be-regular'));
            }
        }
        $this->copyFile($source.'/deploy/bundle/install.sh', $bundle.'/install.sh', 0700);
        $this->copyFile($source.'/deploy/bundle/install-cloudflared.sh', $bundle.'/install-cloudflared.sh', 0700);
        $count = 0;
        foreach (['shared', 'apps'] as $tree) {
            $count += $this->copyTemplates($source.'/deploy/'.$tree, $bundle.'/deploy/'.$tree, 2000 - $count);
        }
        if (glob($bundle.'/deploy/apps/*', GLOB_ONLYDIR) === []) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.the-source-tag-contains-no-application-templates'));
        }
        $this->copyFile($files->path.'/aeris', $bundle.'/aeris', 0700);
        $identity = (new WorkerCertificates)->generate(parse_url($data['url'], PHP_URL_HOST), $files);
        $token = bin2hex(random_bytes(32));
        foreach (['worker.crt' => $identity['server_cert'], 'worker.key' => $identity['server_key'], 'ca.crt' => $identity['ca_cert'], 'token' => $token] as $name => $contents) {
            $files->write('bundle/credentials/'.$name, $contents);
        }
        $metadata = [
            'listen' => '0.0.0.0:'.(parse_url($data['url'], PHP_URL_PORT) ?? 443),
            'version' => $data['version'], 'cloudflared_required' => true,
        ];
        if (isset($data['resource_defaults'])) {
            $metadata['resources'] = $data['resource_defaults'];
        }
        if (isset($data['runtime_version'], $data['runtime_reference'])) {
            $metadata['runtime_version'] = $data['runtime_version'];
            $metadata['runtime_reference'] = $data['runtime_reference'];
        }
        if ($supportsSizing) {
            $files->write('bundle/RESOURCE-SIZING.txt', "The site allowance limits total environment reservations. The installer checks the actual container host and prompts for CPU and memory in interactive mode. Unattended installs use these bundled defaults and still validate them against detected capacity. On Docker Desktop or a shared host, other workloads share the detected capacity; leave them enough headroom.\n\nTo override defaults during installation, run:\n  ./install.sh --cpu-millis 2000 --memory-mb 4096\n\nDefine environment sizes in the portal under Infrastructure. Disk quotas are configured separately on the worker. A size may not fit the remaining resources; admission checks still apply.\n");
        }
        $files->write('bundle/bundle.json', json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $archive = $files->path.'/worker.tar.gz';
        $entries = ['aeris', 'install.sh', 'install-cloudflared.sh', 'deploy', 'bundle.json', 'credentials'];
        if ($supportsSizing) {
            $entries[] = 'RESOURCE-SIZING.txt';
        }
        $this->run(['tar', '-czf', $archive, '-C', $bundle, ...$entries], $files->path);
        if (! is_file($archive) || filesize($archive) === 0 || ! chmod($archive, 0600)) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.could-not-create-the-worker-archive-check'));
        }

        return ['archive' => $archive, 'token' => $token, 'tls_identity' => [
            'ca_cert' => $identity['ca_cert'], 'client_cert' => $identity['client_cert'], 'client_key' => $identity['client_key'],
        ]];
    }

    /**
     * Fetch a fixed-source tag and cross-compile without shell interpolation.
     *
     * @param  string  $source  Private checkout directory.
     * @param  WorkerPrivateFiles  $files  Isolated caches and output.
     * @param  array<string, string>  $data  Validated target and version.
     * @return void
     */
    protected function compile(string $source, WorkerPrivateFiles $files, array $data): void
    {
        $env = [
            'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_TERMINAL_PROMPT' => '0',
            'GIT_CONFIG_COUNT' => '0', 'HOME' => $files->path, 'TMPDIR' => $files->path, 'GOCACHE' => $files->path.'/go-cache',
            'GOMODCACHE' => $files->path.'/go-mod', 'GOWORK' => 'off', 'GOFLAGS' => '-modcacherw',
            'GOENV' => 'off', 'GOTOOLCHAIN' => 'auto', 'GOPROXY' => 'https://proxy.golang.org,direct',
            'GOSUMDB' => 'sum.golang.org', 'GOPRIVATE' => '', 'GONOSUMDB' => '', 'GONOPROXY' => '', 'GOINSECURE' => '',
            'CGO_ENABLED' => '0', 'GOOS' => $data['os'], 'GOARCH' => $data['arch'],
        ];
        $this->run(['git', 'init', '--quiet', $source], $files->path, $env);
        $this->run(['git', '-c', 'protocol.file.allow=never', 'fetch', '--quiet', '--depth=1', self::SOURCE, 'refs/tags/'.$data['version']], $source, $env);
        $this->run(['git', '-c', 'core.hooksPath=/dev/null', 'checkout', '--quiet', '--detach', 'FETCH_HEAD'], $source, $env);
        $this->run(['go', 'build', '-trimpath', '-ldflags', '-X github.com/mirror-and-mountain/aeris-worker/internal/cli.version='.$data['version'],
            '-o', $files->path.'/aeris', './cmd/aeris'], $source, $env);
    }

    /**
     * Copy only bounded regular files, preserving private permissions.
     *
     * @param  string  $source  Trusted checkout file.
     * @param  string  $target  Private destination.
     * @param  int  $mode  Required file mode.
     * @return void
     */
    /**
     * Copy one environment template tree into the bundle.
     *
     * @param  string  $templates  Source template directory.
     * @param  string  $target  Bundle directory to create.
     * @param  int  $limit  Remaining number of entries the bundle may contain.
     * @return int Number of entries copied.
     */
    private function copyTemplates(string $templates, string $target, int $limit): int
    {
        mkdir($target, 0700);
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($templates, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        $count = 0;
        foreach ($entries as $entry) {
            if (++$count > $limit || $entry->isLink()) {
                throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.the-source-templates-contain-unsupported-entries'));
            }
            $path = $target.'/'.substr($entry->getPathname(), strlen($templates) + 1);
            if ($entry->isDir()) {
                mkdir($path, 0700);
            } else {
                $this->copyFile($entry->getPathname(), $path, ($entry->getPerms() & 0111) ? 0700 : 0600);
            }
        }

        return $count;
    }

    private function copyFile(string $source, string $target, int $mode): void
    {
        if (is_link($source) || ! is_file($source) || filesize($source) > 256 * 1024 * 1024 || ! copy($source, $target) || ! chmod($target, $mode)) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.the-source-tag-is-missing-a-required'));
        }
    }

    /**
     * Classify bounded diagnostics without ever reporting source output or paths.
     *
     * @param  array<int, string>  $command  Argument-vector command.
     * @param  string  $directory  Private working directory.
     * @param  array<string, string>  $env  Isolated tool environment.
     * @return void
     */
    protected function run(array $command, string $directory, array $env = []): void
    {
        $budget = ($this->deadline ?? microtime(true) + 600) - microtime(true);
        $stage = basename($command[0]) === 'git' ? 'Git source checkout' : (basename($command[0]) === 'go' ? 'Go cross-compilation' : 'Archive packaging');
        if ($budget <= 0) {
            throw new WorkerBundleFailure(Copy::text('messages.shared.runtime.bundle-stage-budget', ['stage' => $stage]));
        }
        $process = new Process($command, $directory, $env + ['TMPDIR' => $directory], timeout: $budget);
        $diagnostic = '';
        try {
            $code = $process->run(function (string $type, string $buffer) use (&$diagnostic, $process): void {
                $diagnostic = substr($diagnostic.$buffer, -8192);
                $process->clearOutput();
                $process->clearErrorOutput();
            });
        } catch (ProcessTimedOutException) {
            throw new WorkerBundleFailure(Copy::text('messages.shared.runtime.bundle-stage-timeout', ['stage' => $stage]));
        } catch (RuntimeException) {
            throw new WorkerBundleFailure(Copy::text('messages.shared.runtime.bundle-stage-start', ['stage' => $stage]));
        }
        if ($code !== 0) {
            $hint = match (true) {
                preg_match('/couldn.t find remote ref|unknown revision|invalid reference/i', $diagnostic) === 1 => 'Publish the requested version tag with the required worker source.',
                preg_match('/certificate|x509|ssl/i', $diagnostic) === 1 => 'Check system CA trust and dependency HTTPS access; do not disable TLS verification.',
                preg_match('/checksum|SECURITY ERROR/i', $diagnostic) === 1 => 'Investigate the Go module checksum mismatch; do not disable checksum verification.',
                preg_match('/no space left|disk quota/i', $diagnostic) === 1 => 'Free private build storage and check disk quotas.',
                preg_match('/permission denied|operation not permitted/i', $diagnostic) === 1 => 'Check queue worker filesystem and executable permissions.',
                preg_match('/not found|no such file/i', $diagnostic) === 1 => 'Check the selected source tag and git, Go, tar/gzip dependencies.',
                preg_match('/resolve host|dial tcp|network|connection|timeout/i', $diagnostic) === 1 => 'Check outbound GitHub, Go module proxy, checksum and toolchain connectivity.',
                default => 'Reproduce the selected tag and platform in an isolated CLI checkout; check compiler/toolchain compatibility and required bundle files.',
            };
            throw new WorkerBundleFailure(Copy::text('messages.shared.runtime.bundle-stage-failed', ['stage' => $stage, 'code' => $code, 'hint' => $hint]));
        }
    }
}
