<?php

namespace Tests\Unit;

use LogicException;
use MM\Aeris\Organizations\Services\DomainDns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DomainDnsTest extends TestCase
{
    /**
     * Require an actual DNS path to the configured origin, including flattened records.
     *
     * @param  array<string, list<array<string, string>>>  $answers  Isolated DNS responses.
     * @param  bool  $expected  Whether the domain is correctly routed.
     * @return void
     */
    #[DataProvider('routingAnswers')]
    public function test_dns_routing_requires_the_configured_origin(array $answers, bool $expected): void
    {
        $dns = new class($answers) extends DomainDns
        {
            /**
             * Retain deterministic DNS answers.
             *
             * @param  array<string, list<array<string, string>>>  $answers  Responses by hostname.
             * @return void
             */
            public function __construct(private array $answers) {}

            /**
             * Substitute DNS answers without contacting a resolver.
             *
             * @param  string  $name  Requested hostname.
             * @param  int  $type  Requested record types.
             * @return list<array<string, string>> Fixture answers.
             */
            protected function records(string $name, int $type): array
            {
                return $this->answers[$name] ?? throw new LogicException('Unexpected DNS lookup: '.$name);
            }
        };
        $this->assertSame($expected, $dns->routesTo('customer.test', 'origin.test'));
    }

    /**
     * Cover aliases, flattened IPv6, missing records and conflicting routing.
     *
     * @return array<string, array{array<string, list<array<string, string>>>, bool}> DNS scenarios.
     */
    public static function routingAnswers(): array
    {
        return [
            'alias chain' => [[
                'customer.test' => [['target' => 'ALIAS.TEST.']], 'alias.test' => [['target' => 'origin.test']],
                'origin.test' => [['ip' => '192.0.2.1']],
            ], true],
            'flattened IPv6' => [[
                'customer.test' => [['ipv6' => '2001:0db8::1']], 'origin.test' => [['ipv6' => '2001:db8:0:0:0:0:0:1']],
            ], true],
            'wrong address' => [[
                'customer.test' => [['ip' => '192.0.2.2']], 'origin.test' => [['ip' => '192.0.2.1']],
            ], false],
            'mixed addresses' => [[
                'customer.test' => [['ip' => '192.0.2.1'], ['ip' => '192.0.2.2']], 'origin.test' => [['ip' => '192.0.2.1']],
            ], false],
            'alias loop' => [[
                'customer.test' => [['target' => 'alias.test']], 'alias.test' => [['target' => 'customer.test']],
            ], false],
            'missing target' => [[
                'customer.test' => [['target' => 'origin.test']], 'origin.test' => [],
            ], false],
            'missing domain' => [['customer.test' => []], false],
        ];
    }
}
