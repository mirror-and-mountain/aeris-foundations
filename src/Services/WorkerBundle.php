<?php

namespace MM\Aeris\Services;

use FilesystemIterator;
use MM\Aeris\Exceptions\WorkerBundleFailure;
use MM\Aeris\Support\Copy;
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
     * @param  array{name: string, url: string, version: string, os: string, arch: string}  $data  Validated public parameters.
     * @param  WorkerPrivateFiles  $files  Private job workspace.
     * @return array{archive: string, token: string, tls_identity: array<string, string>} Secret-bearing result, never logged.
     */
    public function build(array $data, WorkerPrivateFiles $files): array
    {
        $this->deadline = microtime(true) + 600;
        if (! self::validVersion($data['version']) || ! self::validEndpoint($data['url'])
            || ! in_array($data['os'], ['linux', 'darwin'], true) || ! in_array($data['arch'], ['amd64', 'arm64'], true)) {
            throw new WorkerBundleFailure(Copy::text('messages.worker-bundle.invalid-worker-bundle-parameters-940d06d'));
        }
        $source = $files->path.'/source';
        mkdir($source, 0700);
        $this->compile($source, $files, $data);
        $bundle = $files->path.'/bundle';
        mkdir($bundle, 0700);
        mkdir($bundle.'/credentials', 0700);
        mkdir($bundle.'/deploy', 0700);
        foreach (['deploy', 'deploy/bundle', 'deploy/wordpress'] as $directory) {
            if (is_link($source.'/'.$directory) || ! is_dir($source.'/'.$directory)) {
                throw new WorkerBundleFailure(Copy::text('messages.worker-bundle.the-source-bundle-directories-must-be-regular-cea6d72'));
            }
        }
        $this->copyFile($source.'/deploy/bundle/install.sh', $bundle.'/install.sh', 0700);
        $templates = $source.'/deploy/wordpress';
        if (! is_dir($templates) || is_link($templates)) {
            throw new WorkerBundleFailure(Copy::text('messages.worker-bundle.the-source-tag-does-not-contain-wordpress-7ea38f5'));
        }
        mkdir($bundle.'/deploy/wordpress', 0700);
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($templates, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        $count = 0;
        foreach ($entries as $entry) {
            if (++$count > 2000 || $entry->isLink()) {
                throw new WorkerBundleFailure(Copy::text('messages.worker-bundle.the-source-templates-contain-unsupported-entries-f5ac7e7'));
            }
            $target = $bundle.'/deploy/wordpress/'.substr($entry->getPathname(), strlen($templates) + 1);
            if ($entry->isDir()) {
                mkdir($target, 0700);
            } else {
                $this->copyFile($entry->getPathname(), $target, ($entry->getPerms() & 0111) ? 0700 : 0600);
            }
        }
        if ($count === 0) {
            throw new WorkerBundleFailure(Copy::text('messages.worker-bundle.the-source-tag-contains-no-wordpress-templates-1dfff0d'));
        }
        $this->copyFile($files->path.'/aeris', $bundle.'/aeris', 0700);
        $identity = (new WorkerCertificates)->generate(parse_url($data['url'], PHP_URL_HOST), $files);
        $token = bin2hex(random_bytes(32));
        foreach (['worker.crt' => $identity['server_cert'], 'worker.key' => $identity['server_key'], 'ca.crt' => $identity['ca_cert'], 'token' => $token] as $name => $contents) {
            $files->write('bundle/credentials/'.$name, $contents);
        }
        $files->write('bundle/bundle.json', json_encode([
            'listen' => '0.0.0.0:'.(parse_url($data['url'], PHP_URL_PORT) ?? 443), 'version' => $data['version'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $archive = $files->path.'/worker.tar.gz';
        $this->run(['tar', '-czf', $archive, '-C', $bundle, 'aeris', 'install.sh', 'deploy', 'bundle.json', 'credentials'], $files->path);
        if (! is_file($archive) || filesize($archive) === 0 || ! chmod($archive, 0600)) {
            throw new WorkerBundleFailure(Copy::text('messages.worker-bundle.could-not-create-the-worker-archive-check-efd9ae5'));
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
    private function copyFile(string $source, string $target, int $mode): void
    {
        if (is_link($source) || ! is_file($source) || filesize($source) > 256 * 1024 * 1024 || ! copy($source, $target) || ! chmod($target, $mode)) {
            throw new WorkerBundleFailure(Copy::text('messages.worker-bundle.the-source-tag-is-missing-a-required-7349eb6'));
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
            throw new WorkerBundleFailure(Copy::text('messages.runtime.bundle-stage-budget', ['stage' => $stage]));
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
            throw new WorkerBundleFailure(Copy::text('messages.runtime.bundle-stage-timeout', ['stage' => $stage]));
        } catch (RuntimeException) {
            throw new WorkerBundleFailure(Copy::text('messages.runtime.bundle-stage-start', ['stage' => $stage]));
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
            throw new WorkerBundleFailure(Copy::text('messages.runtime.bundle-stage-failed', ['stage' => $stage, 'code' => $code, 'hint' => $hint]));
        }
    }
}
