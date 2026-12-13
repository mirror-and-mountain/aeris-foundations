<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use MM\Aeris\Sites\Services\EnvironmentSizes;

class PortalPlan extends Model
{
    protected $fillable = ['name', 'enabled', 'archived_at', 'currency', 'monthly_price', 'yearly_price', 'environments'];

    /**
     * Cast catalogue terms.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'archived_at' => 'datetime', 'monthly_price' => 'integer',
            'yearly_price' => 'integer', 'environments' => 'array'];
    }

    /**
     * Capture prices, selected sizes and allocations independently of later edits.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $environments = [];
        foreach ($this->environments as $environment => $id) {
            $size = EnvironmentSizes::find($environment, $id);
            $environments[$environment] = ['id' => $size['id'], 'name' => $size['name'],
                'allocation' => EnvironmentSizes::allocation($size, $environment)];
        }

        return ['name' => $this->name, 'currency' => $this->currency, 'monthly_price' => $this->monthly_price,
            'yearly_price' => $this->yearly_price, 'environments' => $environments];
    }
}
