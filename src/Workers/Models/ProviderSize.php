<?php

namespace MM\Aeris\Workers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;

class ProviderSize extends Model
{
    /**
     * Cast machine limits and monetary amounts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['memory_gb' => 'integer', 'cpu_cores' => 'integer', 'storage_gb' => 'integer',
            'max_environments' => 'integer', 'max_development_environments' => 'integer', 'max_staging_environments' => 'integer',
            'max_production_environments' => 'integer', 'hosting_size_limits' => 'array',
            'monthly_cost' => 'integer', 'monthly_price' => 'integer', 'yearly_price' => 'integer'];
    }

    /**
     * Build the complete worker policy from the current catalog and configured caps.
     *
     * @return array<string, array<string, array<string, mixed>>> Empty when no caps are configured.
     */
    public function hostingSizePolicy(): array
    {
        $limits = $this->hosting_size_limits ?? [];
        if ($limits === []) {
            return [];
        }
        $policy = [];
        foreach (EnvironmentSizes::options() as $environment => $sizes) {
            foreach ($sizes as $size) {
                $id = $size['id'];
                $policy[$environment][$id] = [
                    'max_environments' => (int) ($limits[$environment][$id] ?? 0),
                    'resources' => $size['allocation'],
                ];
                unset($limits[$environment][$id]);
            }
        }
        foreach ($limits as $remaining) {
            if ($remaining !== []) {
                throw ValidationException::withMessages(['sizes' => Copy::text('pages.provider-sizes.hosting-size-missing')]);
            }
        }

        return $policy;
    }
}
