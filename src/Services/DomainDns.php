<?php

namespace MM\Aeris\Services;

use ErrorException;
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
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $records = dns_get_record($name, DNS_TXT);
        } catch (ErrorException $exception) {
            throw new RuntimeException('DNS lookup failed. Check the DNS record and try again.', previous: $exception);
        } finally {
            restore_error_handler();
        }
        if ($records === false) {
            throw new RuntimeException('DNS lookup failed. Check the DNS record and try again.');
        }

        return array_values(array_filter(array_column($records, 'txt'), 'is_string'));
    }
}
