<?php

namespace Tests\Unit;

use MM\Aeris\Workers\Exceptions\WorkerRejected;
use PHPUnit\Framework\TestCase;

class WorkerRejectedTest extends TestCase
{
    /**
     * Worker error bodies become one short readable sentence, or nothing when they carry no detail.
     *
     * @return void
     */
    public function test_reason_from_strips_worker_prefixes_and_ignores_bare_codes(): void
    {
        $this->assertSame('The theme volume is missing.', WorkerRejected::reasonFrom('{"error":"site operation conflicts with its current state: the theme volume is missing"}'));
        $this->assertSame('Port is taken!', WorkerRejected::reasonFrom('{"message":"invalid site request; port is taken!","error":"ignored"}'));
        $this->assertSame('Disk full line two.', WorkerRejected::reasonFrom("disk full\nline two"));
        $this->assertNull(WorkerRejected::reasonFrom('{"error":"site_conflict"}'));
        $this->assertNull(WorkerRejected::reasonFrom('{"error":"site not found"}'));
        $this->assertNull(WorkerRejected::reasonFrom('{"error":{"nested":true}}'));
        $this->assertSame(301, mb_strlen(WorkerRejected::reasonFrom(str_repeat('a b ', 200))));
    }
}
