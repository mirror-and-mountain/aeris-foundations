<?php

namespace MM\Aeris\Portal\Services;

use DirectoryIterator;
use Illuminate\Support\Str;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Services\WorkerVersion;
use RuntimeException;
use Throwable;

class PortalLogs
{
    public const BYTES_PER_FILE = 262144;

    private const MAX_FILES = 5;

    private const MAX_ENTRIES = 100;

    private const HEADER = '/^\[(\d{4}-\d{2}-\d{2})[^\]\r\n]*\][ \t]+[^ \t\r\n]+\.(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY):/mi';

    public function channels(): array
    {
        $channels = config('logging.channels');
        if (! is_array($channels)) {
            throw new RuntimeException('Portal logging configuration is unavailable.');
        }

        return array_filter($channels, fn ($channel) => is_array($channel) && in_array($channel['driver'] ?? null, ['single', 'daily'], true));
    }

    /**
     * Read a bounded local log window with redaction, filters and display metadata.
     *
     * @param  array<string, mixed>  $channel  Supported Laravel file-channel configuration.
     * @param  array<string, mixed>  $filters  Validated view, severity, date and text filters.
     * @return array{entries: array<int, array<string, mixed>>, partial: bool}
     */
    public function read(array $channel, array $filters): array
    {
        if (! empty($channel['formatter']) || ! empty($channel['tap'])) {
            throw new RuntimeException('This log channel uses an unsupported custom format.');
        }
        $root = realpath(storage_path('logs'));
        $path = $channel['path'] ?? null;
        if ($root === false || ! is_string($path) || $path === '' || str_contains($path, "\0")
            || ! str_starts_with($path, '/') || preg_match('~(?:^|/)\.\.?(/|$)~', $path)) {
            throw new RuntimeException('The log channel has an invalid or unavailable local path.');
        }
        $directory = dirname($path);
        $realDirectory = realpath($directory);
        if ($realDirectory === false || ($realDirectory !== $root && ! str_starts_with($realDirectory, $root.'/'))
            || ($directory !== $root && ! str_starts_with($directory, $root.'/')) || $directory !== $realDirectory) {
            throw new RuntimeException('The log channel has an invalid or unavailable local path.');
        }

        $partial = false;
        $files = [];
        if ($channel['driver'] === 'single') {
            $files = [$path];
        } else {
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $name = pathinfo($path, PATHINFO_FILENAME);
            $pattern = '/^'.preg_quote($name, '/').'-\d{4}-\d{2}-\d{2}'.($extension !== '' ? '\.'.preg_quote($extension, '/') : '').'$/D';
            try {
                $count = 0;
                foreach (new DirectoryIterator($directory) as $file) {
                    if (++$count > 1000) {
                        throw new RuntimeException('The log directory is too large to inspect safely.');
                    }
                    if (preg_match($pattern, $file->getFilename())) {
                        $files[] = $file->getPathname();
                    }
                }
            } catch (Throwable $e) {
                throw new RuntimeException('The log directory could not be inspected safely.', previous: $e);
            }
            rsort($files, SORT_STRING);
            if (count($files) > self::MAX_FILES) {
                $files = array_slice($files, 0, self::MAX_FILES);
                $partial = true;
            }
        }
        if ($files === []) {
            if ($filters['allow_empty'] ?? false) {
                return ['entries' => [], 'partial' => false];
            }
            throw new RuntimeException('No files are available for this log channel.');
        }

        $entries = [];
        foreach ($files as $file) {
            [$content, $cut] = $this->tail($file, $root);
            $partial = $partial || $cut;
            $content = $this->redact($content);
            preg_match_all(self::HEADER, $content, $matches, PREG_OFFSET_CAPTURE);
            if ($cut && count($matches[0]) > 0) {
                // The first apparent header may be inside the truncated entry.
                array_shift($matches[0]);
                array_shift($matches[1]);
                array_shift($matches[2]);
            }
            if (! $cut && trim($content) !== '' && ($matches[0][0][1] ?? -1) !== 0) {
                throw new RuntimeException('The log file has an unsupported or incomplete format.');
            }
            for ($i = count($matches[0]) - 1; $i >= 0; $i--) {
                $start = $matches[0][$i][1];
                $end = $matches[0][$i + 1][1] ?? strlen($content);
                $text = substr($content, $start, $end - $start);
                $date = $matches[1][$i][0];
                $level = strtoupper($matches[2][$i][0]);
                $firstLine = strtok($text, "\n") ?: '';
                preg_match('/^\[([^\]]+)\]\s+\S+:\s*(.*)$/', $firstLine, $header);
                $summary = $header[2] ?? $firstLine;
                $context = null;
                if (preg_match('/(\{.*\})\s*$/', $summary, $json)) {
                    $decoded = json_decode($json[1], true);
                    $context = is_array($decoded) ? $decoded : null;
                }
                if (($filters['view'] ?? 'verbose') === 'simple') {
                    $operation = is_string($context['operation'] ?? null)
                        ? config('aeris-copy.pages.settings.logs.operations.'.$context['operation']) : null;
                    $event = is_string($context['event'] ?? null)
                        ? config('aeris-copy.pages.settings.logs.events.'.$context['event']) : null;
                    if (! is_string($operation) || ! is_string($event)) {
                        continue;
                    }
                    if (($context['operation'] ?? null) === 'lifecycle' && is_string($context['action'] ?? null)) {
                        $operation = config('aeris-copy.pages.settings.logs.actions.'.$context['action'], $operation);
                    }
                    $summary = $operation.' — '.$event;
                    if (($context['operation'] ?? null) === 'runtime'
                        && is_string($context['previous_version'] ?? null) && WorkerVersion::valid($context['previous_version'])
                        && is_string($context['version'] ?? null) && WorkerVersion::valid($context['version'])) {
                        $recovery = ($context['recovery'] ?? false) === true;
                        $summary .= ' — '.Copy::text('pages.settings.logs.runtime-transition', [
                            'from' => $recovery ? $context['version'] : $context['previous_version'],
                            'to' => $recovery ? $context['previous_version'] : $context['version'],
                        ]);
                    }
                }
                if (($filters['severity'] ?? '') !== '' && $filters['severity'] !== $level
                    || ($filters['from'] ?? '') !== '' && $date < $filters['from']
                    || ($filters['to'] ?? '') !== '' && $date > $filters['to']
                    || ($filters['q'] ?? '') !== '' && stripos($text, $filters['q']) === false) {
                    continue;
                }
                if (count($entries) >= self::MAX_ENTRIES) {
                    $partial = true;

                    continue;
                }
                $reference = [];
                if (($filters['view'] ?? '') === 'stripe' && is_array($context)) {
                    $summary = trim(substr($summary, 0, -strlen($json[1] ?? '')));
                    if (is_string($context['error'] ?? null)) {
                        $summary .= ' — '.$context['error'];
                    }
                    $reference = array_filter([$context['request_id'] ?? null, $context['event_id'] ?? null], 'is_string');
                }
                if (($filters['view'] ?? '') === 'mail' && is_array($context)) {
                    if (is_string($context['mail_event'] ?? null)) {
                        $summary = config('aeris-copy.pages.alerts.mail-events.'.$context['mail_event'], $summary);
                    }
                    $reference = is_array($context['recipients'] ?? null) ? array_filter($context['recipients'], 'is_string') : [];
                }
                if (is_array($context)) {
                    if (($filters['view'] ?? 'verbose') !== 'simple') {
                        if (($context['operation'] ?? null) && ($context['event'] ?? null)
                            && is_string($context['operation']) && is_string($context['event'])) {
                            $summary = $context['operation'].' — '.$context['event'];
                            if (($context['operation'] ?? null) === 'worker_rpc'
                                && is_string($context['method'] ?? null) && is_string($context['path'] ?? null)) {
                                $summary = $context['method'].' '.$context['path'].' — '.$context['event'];
                            } elseif (is_string($context['action'] ?? null)) {
                                $summary .= ' — '.$context['action'];
                            }
                            if (is_string($context['phase'] ?? null)) {
                                $summary .= ' — '.$context['phase'];
                            }
                        }
                    }
                    foreach (['site_id' => 'Site', 'environment_id' => 'Environment', 'worker_id' => 'Worker'] as $key => $label) {
                        if ((is_int($context[$key] ?? null) && $context[$key] > 0)
                            || ($key === 'site_id' && Str::isUlid($context[$key] ?? null))) {
                            $reference[] = $label.' #'.$context[$key];
                        }
                    }
                    foreach (['environment_ids' => 'Environment', 'worker_ids' => 'Worker'] as $key => $label) {
                        if (is_array($context[$key] ?? null)) {
                            foreach (array_slice($context[$key], 0, 16) as $id) {
                                if (is_int($id) && $id > 0) {
                                    $reference[] = $label.' #'.$id;
                                }
                            }
                        }
                    }
                }
                $entries[] = ['text' => $text, 'date' => $date, 'severity' => $level,
                    'timestamp' => $header[1] ?? $date, 'summary' => mb_strimwidth($summary, 0, 180, '…'),
                    'reference' => implode(' · ', $reference),
                    'subject' => is_string($context['subject'] ?? null) ? $context['subject'] : null];
            }
        }

        return ['entries' => $entries, 'partial' => $partial];
    }

    private function tail(string $path, string $root): array
    {
        clearstatcache(true, $path);
        $real = realpath($path);
        $stat = @lstat($path);
        if ($real === false || $real !== $path || ! str_starts_with($real, $root.'/') || $stat === false
            || ($stat['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException('A log file is unavailable or has an unsafe path.');
        }
        if (($stat['mode'] & 0444) === 0) {
            throw new RuntimeException('A log file could not be opened.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('A log file could not be opened.');
        }
        try {
            $opened = fstat($handle);
            if ($opened === false || $opened['ino'] !== $stat['ino'] || $opened['dev'] !== $stat['dev']
                || ($opened['mode'] & 0170000) !== 0100000 || $opened['size'] < 0) {
                throw new RuntimeException('A log file changed while opening.');
            }
            $size = $opened['size'];
            $cut = $size > self::BYTES_PER_FILE;
            if (fseek($handle, max(0, $size - self::BYTES_PER_FILE)) !== 0) {
                throw new RuntimeException('A log file could not be read.');
            }
            $content = '';
            $remaining = min($size, self::BYTES_PER_FILE);
            while ($remaining > 0) {
                $chunk = @fread($handle, $remaining);
                if ($chunk === false || $chunk === '') {
                    throw new RuntimeException('A log file could not be read completely.');
                }
                $content .= $chunk;
                $remaining -= strlen($chunk);
            }

            return [$content, $cut];
        } finally {
            fclose($handle);
        }
    }

    private function redact(string $text): string
    {
        $text = preg_replace('/-----BEGIN [^\r\n-]*PRIVATE KEY-----[\s\S]*?(?:-----END [^\r\n-]*PRIVATE KEY-----|\z)/i', '[REDACTED PRIVATE KEY]', $text);
        $text = preg_replace('~(https?://)[^/\s@]+@~i', '$1[REDACTED]@', $text);
        $text = preg_replace('/\b(authorization|proxy-authorization|cookie|set-cookie)\s*:\s*[^\r\n]*/i', '$1: [REDACTED]', $text);
        $text = preg_replace('/\b(Bearer|Basic)\s+[a-z0-9._~+\/=-]+/i', '$1 [REDACTED]', $text);
        $text = preg_replace('/(?<![a-z0-9_-])(["\']?(?:[a-z0-9_-]{1,64}[_-])?(?:password|passwd|pwd|secret|token|api[_-]?key|access[_-]?key|credential|authorization|cookie)["\']?\s*[:=]\s*)(?:"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|[^\s,;&}\]]+)/i', '$1[REDACTED]', $text);

        return $text ?? '[Entry could not be safely redacted]';
    }
}
