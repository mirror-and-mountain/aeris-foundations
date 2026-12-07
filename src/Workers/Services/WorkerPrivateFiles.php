<?php

namespace MM\Aeris\Workers\Services;

use FilesystemIterator;
use Illuminate\Filesystem\Filesystem;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Exceptions\WorkerBundleFailure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class WorkerPrivateFiles
{
    public readonly string $path;

    /**
     * Reserve private storage and arrange normal-shutdown cleanup.
     *
     * @return void
     */
    public function __construct()
    {
        $root = storage_path('app/private/worker-bundles');
        if (is_link(storage_path('app/private')) || is_link($root) || (! is_dir($root) && ! mkdir($root, 0700, true)) || ! chmod($root, 0700)) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.private-worker-storage-is-unavailable-check-queue'));
        }
        $this->path = $root.'/'.bin2hex(random_bytes(24));
        if (! mkdir($this->path, 0700)) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.private-worker-storage-is-unavailable-check-queue'));
        }
        register_shutdown_function(fn () => $this->clean());
    }

    /**
     * Write a private workspace file without exposing its contents.
     *
     * @param  string  $name  Internal relative filename.
     * @param  string  $contents  Private file bytes.
     * @param  int  $mode  File permissions.
     * @return string Absolute workspace filename.
     */
    public function write(string $name, #[\SensitiveParameter] string $contents, int $mode = 0600): string
    {
        $path = $this->path.'/'.$name;
        if (file_put_contents($path, $contents, LOCK_EX) === false || ! chmod($path, $mode)) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.could-not-write-private-worker-files-check'));
        }

        return $path;
    }

    /**
     * Remove all workspace files without traversing symbolic links.
     *
     * @return void
     */
    public function clean(): void
    {
        self::remove($this->path);
    }

    /**
     * Remove killed-job workspaces older than the maximum job lifetime.
     *
     * @return void
     */
    public static function expire(): void
    {
        foreach (glob(storage_path('app/private/worker-bundles/*')) as $path) {
            if (preg_match('/\A[0-9a-f]{48}\z/', basename($path)) && ! is_link($path) && filemtime($path) < now()->subHours(2)->timestamp) {
                self::remove($path);
            }
        }
    }

    /**
     * Remove a reserved directory, making read-only Go caches deletable.
     *
     * @param  string  $path  Internal workspace directory.
     * @return void
     */
    private static function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($entries as $entry) {
                if (! $entry->isLink() && $entry->isDir()) {
                    chmod($entry->getPathname(), 0700);
                }
            }
            (new Filesystem)->deleteDirectory($path);
        }
    }
}
