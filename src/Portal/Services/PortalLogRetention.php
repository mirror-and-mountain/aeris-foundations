<?php

namespace MM\Aeris\Portal\Services;

use DateTimeImmutable;
use DirectoryIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Portal\Models\PortalSetting;
use RuntimeException;

class PortalLogRetention
{
    /**
     * Rotate supported local files without Monolog's independent count-based deletion.
     */
    public static function configureChannels(): void
    {
        $channels = config('logging.channels');
        if (! is_array($channels)) {
            return;
        }
        foreach ($channels as $name => $channel) {
            if (! self::supported($channel)) {
                continue;
            }
            $channel['driver'] = 'daily';
            $channel['max_files'] = 0;
            $channel['locking'] = true;
            $channels[$name] = $channel;
        }
        config(['logging.channels' => $channels]);
    }

    /**
     * Delete only expired dated files belonging to configured local daily channels.
     *
     * @return array{removed: int, busy: int}
     */
    public function prune(): array
    {
        return Cache::lock('portal-log-retention', 1200)->block(5, fn () => DB::transaction(fn () => $this->pruneLocked()));
    }

    private function pruneLocked(): array
    {
        $channels = config('logging.channels');
        if (! is_array($channels)) {
            throw new RuntimeException('Portal log configuration is unavailable.');
        }
        $days = PortalSetting::query()->lockForUpdate()->find(1)?->log_retention_days ?? 30;
        if (! is_int($days) || $days < 1 || $days > 3650) {
            throw new RuntimeException('Portal log retention is invalid.');
        }
        $root = realpath(storage_path('logs'));
        if ($root === false) {
            throw new RuntimeException('The portal log directory is unavailable.');
        }
        $cutoff = now()->startOfDay()->subDays($days);
        $seen = [];
        $removed = 0;
        $busy = 0;
        foreach ($channels as $channel) {
            if (! self::supported($channel) || $channel['driver'] !== 'daily') {
                continue;
            }
            $path = $channel['path'];
            $directory = dirname($path);
            $actual = realpath($directory);
            if ($actual === false || $directory !== $actual || ($actual !== $root && ! str_starts_with($actual, $root.'/'))) {
                throw new RuntimeException('A portal log channel has an unsafe or unavailable directory.');
            }
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $name = pathinfo($path, PATHINFO_FILENAME);
            $pattern = '/^'.preg_quote($name, '/').'-(\d{4}-\d{2}-\d{2})'.($extension !== '' ? '\.'.preg_quote($extension, '/') : '').'$/D';
            $scanned = 0;
            foreach (new DirectoryIterator($directory) as $entry) {
                if (++$scanned > 10000) {
                    throw new RuntimeException('A portal log directory is too large to inspect safely.');
                }
                if (! preg_match($pattern, $entry->getFilename(), $match) || $match[1] >= $cutoff->format('Y-m-d')) {
                    continue;
                }
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $match[1]);
                if ($date === false || $date->format('Y-m-d') !== $match[1]) {
                    continue;
                }
                $result = $this->removeExpired($entry->getPathname(), $root, $cutoff->timestamp);
                $removed += (int) ($result === 'removed');
                $busy += (int) ($result === 'busy');
            }
        }

        return ['removed' => $removed, 'busy' => $busy];
    }

    private static function supported(mixed $channel): bool
    {
        if (! is_array($channel) || ! in_array($channel['driver'] ?? null, ['single', 'daily'], true)
            || ! empty($channel['formatter']) || ! empty($channel['tap']) || ! is_string($channel['path'] ?? null)) {
            return false;
        }
        $path = $channel['path'];
        $root = rtrim(storage_path('logs'), '/');

        return ! str_contains($path, "\0") && ! preg_match('~(?:^|/)\.\.?(/|$)~', $path)
            && str_starts_with($path, $root.'/') && basename($path) !== '';
    }

    private function removeExpired(string $path, string $root, int $cutoff): string
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000
            || realpath($path) !== $path || ! str_starts_with($path, $root.'/')) {
            throw new RuntimeException('An expired portal log has an unsafe or unavailable path.');
        }
        if (($stat['mode'] & 0444) === 0) {
            throw new RuntimeException('An expired portal log could not be opened.');
        }
        if ($stat['mtime'] >= $cutoff) {
            return 'busy';
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('An expired portal log could not be opened.');
        }
        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                return 'busy';
            }
            $opened = fstat($handle);
            clearstatcache(true, $path);
            $current = @lstat($path);
            if ($opened === false || $current === false || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']
                || ($current['mode'] & 0170000) !== 0100000 || realpath($path) !== $path) {
                throw new RuntimeException('An expired portal log changed during cleanup.');
            }
            if ($opened['mtime'] >= $cutoff) {
                return 'busy';
            }
            if (! @unlink($path)) {
                throw new RuntimeException('An expired portal log could not be removed.');
            }

            return 'removed';
        } finally {
            fclose($handle);
        }
    }
}
