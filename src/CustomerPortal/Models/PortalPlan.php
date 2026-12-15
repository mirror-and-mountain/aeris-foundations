<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;
use MM\Aeris\Sites\Services\EnvironmentSizes;

class PortalPlan extends Model
{
    protected $fillable = ['name', 'enabled', 'archived_at', 'currency', 'monthly_price', 'yearly_price', 'environments', 'included_domains'];

    /**
     * Cast catalogue terms.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'archived_at' => 'datetime', 'monthly_price' => 'integer',
            'yearly_price' => 'integer', 'environments' => 'array', 'included_domains' => 'array',
            'stripe_livemode' => 'boolean', 'stripe_synced_at' => 'datetime'];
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
            'yearly_price' => $this->yearly_price, 'environments' => $environments,
            'included_domains' => array_values(array_intersect($this->included_domains ?? [], array_keys($environments)))];
    }

    /**
     * Bind displayed checkout terms to this plan for an explicit retry review.
     *
     * @param  array<string, mixed>  $snapshot  Current plan terms.
     * @return string
     */
    public function checkoutTermsToken(array $snapshot): string
    {
        return hash_hmac('sha256', json_encode([$this->id, $snapshot], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
