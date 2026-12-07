<?php

namespace MM\Aeris\Organizations\Services;

use ErrorException;
use MM\Aeris\Support\Copy;
use RuntimeException;

class DomainDns
{
    /**
     * Read TXT records without treating DNS errors as missing records.
     *
     * @param  string  $name
     * @return list<string>
     */
    public function txtRecords(string $name): array
    {
        return array_values(array_filter(array_column($this->records($name, DNS_TXT), 'txt'), 'is_string'));
    }

    /**
     * Check a CNAME chain or flattened addresses against the configured routing target.
     *
     * @param  string  $hostname  The customer hostname.
     * @param  string  $target  The configured public origin hostname.
     * @return bool Whether public DNS resolves through the expected target.
     */
    public function routesTo(string $hostname, string $target): bool
    {
        $target = strtolower(rtrim($target, '.'));
        $name = strtolower(rtrim($hostname, '.'));
        $visited = [];
        $addresses = static fn (array $answers): array => array_map(
            static fn (string $address): string => bin2hex(inet_pton($address)),
            array_merge(array_column($answers, 'ip'), array_column($answers, 'ipv6')),
        );
        for ($depth = 0; $depth < 8; $depth++) {
            if ($name === $target) {
                return $addresses($this->records($target, DNS_A | DNS_AAAA)) !== [];
            }
            if (isset($visited[$name])) {
                return false;
            }
            $visited[$name] = true;
            $records = $this->records($name, DNS_CNAME | DNS_A | DNS_AAAA);
            $aliases = array_column($records, 'target');
            if (count($aliases) === 1) {
                $name = strtolower(rtrim($aliases[0], '.'));

                continue;
            }
            if ($aliases !== []) {
                return false;
            }
            $actual = $addresses($records);
            if ($actual === []) {
                return false;
            }
            $expected = $addresses($this->records($target, DNS_A | DNS_AAAA));

            return $expected !== [] && array_diff($actual, $expected) === [];
        }

        return false;
    }

    /**
     * Read DNS answers while preserving lookup failures as explicit errors.
     *
     * @param  string  $name  Fully qualified record name.
     * @param  int  $type  DNS record-type mask.
     * @return list<array<string, mixed>> Resolver answers.
     */
    protected function records(string $name, int $type): array
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $records = dns_get_record($name, $type);
        } catch (ErrorException $exception) {
            throw new RuntimeException(Copy::text('messages.domains.dns.dns-lookup-failed-check-the-dns-record'), previous: $exception);
        } finally {
            restore_error_handler();
        }
        if ($records === false) {
            throw new RuntimeException(Copy::text('messages.domains.dns.dns-lookup-failed-check-the-dns-record'));
        }

        return $records;
    }
}
