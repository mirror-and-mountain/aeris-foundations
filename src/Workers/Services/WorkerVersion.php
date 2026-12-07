<?php

namespace MM\Aeris\Workers\Services;

use InvalidArgumentException;
use MM\Aeris\Support\Copy;

final class WorkerVersion
{
    /**
     * Validate a bounded, v-prefixed SemVer tag including prerelease identifiers.
     *
     * @param  string  $version  GitHub tag or worker-reported version.
     * @return bool
     */
    public static function valid(string $version): bool
    {
        if (strlen($version) > 100 || ! preg_match('/\Av(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/', $version, $parts)) {
            return false;
        }
        foreach (explode('.', $parts[4] ?? '') as $identifier) {
            if (ctype_digit($identifier) && strlen($identifier) > 1 && $identifier[0] === '0') {
                return false;
            }
        }

        return true;
    }

    /**
     * Compare SemVer precedence without integer overflow or PHP prerelease aliases.
     *
     * @param  string  $left  Valid version.
     * @param  string  $right  Valid version.
     * @return int Negative, zero or positive precedence; build metadata is ignored.
     */
    public static function compare(string $left, string $right): int
    {
        if (! self::valid($left) || ! self::valid($right)) {
            throw new InvalidArgumentException(Copy::text('messages.workers.version.cannot-compare-invalid-worker-versions'));
        }
        $split = static function (string $version): array {
            $parts = explode('-', explode('+', substr($version, 1), 2)[0], 2);

            return [explode('.', $parts[0]), isset($parts[1]) ? explode('.', $parts[1]) : []];
        };
        [$a, $preA] = $split($left);
        [$b, $preB] = $split($right);
        foreach ($a as $index => $number) {
            $result = self::number($number, $b[$index]);
            if ($result !== 0) {
                return $result;
            }
        }
        if ($preA === [] || $preB === []) {
            return ($preB !== [] ? 1 : 0) - ($preA !== [] ? 1 : 0);
        }
        foreach ($preA as $index => $identifier) {
            if (! isset($preB[$index])) {
                return 1;
            }
            $other = $preB[$index];
            $numeric = ctype_digit($identifier);
            $otherNumeric = ctype_digit($other);
            $result = $numeric && $otherNumeric ? self::number($identifier, $other)
                : ($numeric !== $otherNumeric ? ($numeric ? -1 : 1) : strcmp($identifier, $other));
            if ($result !== 0) {
                return $result;
            }
        }

        return count($preA) <=> count($preB);
    }

    /**
     * Keep stable installations on the stable channel.
     *
     * @param  string  $candidate  Valid available tag.
     * @param  string  $installed  Valid observed running version.
     * @return bool
     */
    public static function upgrade(string $candidate, string $installed): bool
    {
        return self::valid($candidate) && self::valid($installed)
            && (str_contains(explode('+', $installed)[0], '-') || ! str_contains(explode('+', $candidate)[0], '-'))
            && self::compare($candidate, $installed) > 0;
    }

    /**
     * Compare unsigned decimal identifiers without casting to machine integers.
     *
     * @param  string  $left  Decimal identifier.
     * @param  string  $right  Decimal identifier.
     * @return int
     */
    private static function number(string $left, string $right): int
    {
        return (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
    }
}
