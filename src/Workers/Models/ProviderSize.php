<?php

namespace MM\Aeris\Workers\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderSize extends Model
{
    /**
     * Cast machine specifications and optional type caps.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['memory_gb' => 'integer', 'cpu_cores' => 'integer', 'storage_gb' => 'integer',
            'max_development_environments' => 'integer', 'max_staging_environments' => 'integer',
            'max_production_environments' => 'integer'];
    }

    /**
     * Calculate the CPU and memory left for sites after the recommended host reserve.
     *
     * The host keeps at least 10% of the machine, and at least
     * 250 millicores and 256 MiB, for the operating system, Docker and the worker.
     *
     * @param  int  $cpuCores  Advertised CPU cores.
     * @param  int  $memoryGb  Advertised memory in GB.
     * @return array{cpu_millis: int, memory_mb: int} Zero when the machine is too small.
     */
    public static function usableFor(int $cpuCores, int $memoryGb): array
    {
        $cpu = $cpuCores * 1000;
        $memory = $memoryGb * 1024;

        return [
            'cpu_millis' => max(0, $cpu - max(250, intdiv($cpu, 10))),
            'memory_mb' => max(0, $memory - max(256, intdiv($memory, 10))),
        ];
    }

    /**
     * Calculate this machine's CPU and memory available to sites.
     *
     * @return array{cpu_millis: int, memory_mb: int}
     */
    public function usableCapacity(): array
    {
        return self::usableFor((int) $this->cpu_cores, (int) $this->memory_gb);
    }
}
