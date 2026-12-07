<?php

namespace MM\Aeris\Portal\Services;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;
use RuntimeException;

class LocalAuditLog
{
    /**
     * Write only explicit audit fields, excluding global logging context and processors.
     *
     * @param  string  $channel  Configured local daily channel.
     * @param  string  $message  Fixed event description.
     * @param  array<string, mixed>  $context  Allowlisted audit metadata.
     * @param  bool  $warning  Whether the event describes a failure.
     * @return void
     */
    public static function write(string $channel, string $message, array $context, bool $warning = false): void
    {
        $config = config('logging.channels.'.$channel);
        $path = is_array($config) ? ($config['path'] ?? null) : null;
        $root = realpath(storage_path('logs'));
        if (! is_array($config) || ($config['driver'] ?? null) !== 'daily' || ! is_string($path)
            || $root === false || str_contains($path, "\0") || preg_match('~(?:^|/)\.\.?(/|$)~', $path)
            || dirname($path) !== realpath(dirname($path))
            || (dirname($path) !== $root && ! str_starts_with(dirname($path), $root.'/'))
            || ! empty($config['tap']) || ! empty($config['formatter'])) {
            throw new RuntimeException('Invalid local audit log configuration.');
        }
        $handler = new RotatingFileHandler($path, 0, Level::Info, true, $config['permission'] ?? 0640, true);
        if (is_link($handler->getUrl())) {
            throw new RuntimeException('Unsafe local audit log destination.');
        }
        $handler->setFormatter(new LineFormatter(null, 'Y-m-d H:i:s', true, true, true));
        (new Logger($channel, [$handler]))->log($warning ? Level::Warning : Level::Info, $message, $context);
    }
}
