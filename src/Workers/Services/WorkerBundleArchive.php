<?php

namespace MM\Aeris\Workers\Services;

use Illuminate\Support\Facades\Crypt;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Exceptions\WorkerBundleFailure;
use MM\Aeris\Workers\Models\WorkerBundleBuild;

class WorkerBundleArchive
{
    /**
     * Persist only an encrypted archive under an unguessable build identifier.
     *
     * @param  string  $id  Build UUID.
     * @param  string  $archive  Completed private tar archive.
     * @return void
     */
    public function store(string $id, string $archive): void
    {
        if (filesize($archive) > 24 * 1024 * 1024) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.compressed-bundle-exceeds-the-24-mib-download'));
        }
        $path = $this->path($id);
        $encrypted = Crypt::encryptString(file_get_contents($archive));
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.could-not-reserve-private-download-storage-check'));
        }
        try {
            chmod($path, 0600);
            if (fwrite($handle, $encrypted) !== strlen($encrypted)) {
                throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.could-not-persist-the-encrypted-download-check'));
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read a claimed archive, verifying authenticated encryption.
     *
     * @param  string  $id  Build UUID.
     * @return string Decrypted tar.gz bytes; never log this value.
     */
    public function read(string $id): string
    {
        return Crypt::decryptString(file_get_contents($this->path($id)));
    }

    /**
     * Remove the private result after consumption or expiry.
     *
     * @param  string  $id  Build UUID.
     * @return void
     */
    public function delete(string $id): void
    {
        $path = $this->path($id);
        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * Expire records and remove orphaned encrypted files left by killed jobs.
     *
     * @return void
     */
    public function expire(): void
    {
        WorkerPrivateFiles::expire();
        WorkerBundleBuild::where('expires_at', '<=', now())->whereIn('state', ['queued', 'building', 'ready', 'consumed'])
            ->each(function (WorkerBundleBuild $build): void {
                $build->update(['state' => 'expired']);
                $this->delete($build->id);
            });
        foreach (glob(dirname($this->path('00000000-0000-0000-0000-000000000000')).'/*.enc') as $path) {
            if (filemtime($path) < now()->subHours(2)->timestamp) {
                unlink($path);
            }
        }
    }

    /**
     * Resolve a private filename without accepting arbitrary paths.
     *
     * @param  string  $id  Build UUID.
     * @return string Absolute encrypted archive path.
     */
    private function path(string $id): string
    {
        if (! preg_match('/\A[0-9a-f-]{36}\z/', $id)) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.invalid-bundle-identifier'));
        }
        $root = storage_path('app/private/worker-bundle-downloads');
        if (is_link(storage_path('app/private')) || is_link($root) || (! is_dir($root) && ! mkdir($root, 0700, true)) || ! chmod($root, 0700)) {
            throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.private-download-storage-is-unavailable-check-storage'));
        }

        return $root.'/'.$id.'.enc';
    }
}
