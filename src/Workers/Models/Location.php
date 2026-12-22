<?php

namespace MM\Aeris\Workers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Location extends Model
{
    protected $fillable = ['name'];

    /**
     * Get the pools that place sites in this location.
     *
     * @return HasMany
     */
    public function pools(): HasMany
    {
        return $this->hasMany(WorkerPool::class);
    }

    /**
     * Count the connectors, pools and plans that rely on this location.
     *
     * @return array{connectors: int, pools: int, plans: int}
     */
    public function usage(): array
    {
        return [
            'connectors' => DB::table('provisioning_connectors')->where('location_id', $this->id)->count(),
            'pools' => DB::table('worker_pools')->where('location_id', $this->id)->count(),
            'plans' => DB::table('portal_plan_locations')->where('location_id', $this->id)->count(),
        ];
    }
}
