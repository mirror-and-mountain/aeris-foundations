<?php

namespace MM\Aeris\Workers\Services;

class WorkerBundleSizing
{
    /**
     * Recommend a starting budget using the worker's minimum host headroom.
     *
     * @param  int  $cores  Container-host CPU cores.
     * @param  int  $memoryMb  Container-host memory in MiB.
     * @return array{cpu_millis: int, memory_mb: int} Installer defaults.
     */
    public static function recommend(int $cores, int $memoryMb): array
    {
        $cpu = $cores * 1000;
        $usableCpu = $cpu - max(250, intdiv($cpu, 10));
        $usableMemory = $memoryMb - max(256, intdiv($memoryMb, 10));

        return [
            'cpu_millis' => $usableCpu,
            'memory_mb' => $usableMemory,
        ];
    }
}
