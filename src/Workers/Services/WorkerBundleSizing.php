<?php

namespace MM\Aeris\Workers\Services;

use MM\Aeris\Sites\Services\ResourcePlans;

class WorkerBundleSizing
{
    /**
     * Recommend a starting budget using the worker's minimum host headroom.
     *
     * @param  int  $cores  Container-host CPU cores.
     * @param  int  $memoryMb  Container-host memory in MiB.
     * @return array{cpu_millis: int, memory_mb: int, max_sites: int} Installer defaults.
     */
    public static function recommend(int $cores, int $memoryMb): array
    {
        $cpu = $cores * 1000;
        $usableCpu = $cpu - max(250, intdiv($cpu, 10));
        $usableMemory = $memoryMb - max(256, intdiv($memoryMb, 10));
        $standard = ResourcePlans::total(ResourcePlans::profiles()['standard']);

        return [
            'cpu_millis' => $usableCpu,
            'memory_mb' => $usableMemory,
            'max_sites' => max(1, min(intdiv($usableCpu, $standard['cpu_millis']), intdiv($usableMemory, $standard['memory_mb']))),
        ];
    }

    /**
     * Return exact environment costs for the portal's advertised presets.
     *
     * @return array<string, array<string, array<string, int>>> CPU, memory and disk totals by size and environment.
     */
    public static function environmentCosts(): array
    {
        $costs = [];
        foreach (ResourcePlans::profiles() as $size => $plan) {
            foreach ($plan as $environment => $allocation) {
                $costs[$size][$environment] = ResourcePlans::total([$allocation]);
            }
        }

        return $costs;
    }
}
