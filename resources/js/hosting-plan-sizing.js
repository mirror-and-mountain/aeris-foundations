export function hostingPlanSizing(sizes, providers, pools, selections, providerId, poolId) {
    return {
        sizes, providers, pools, selections: {...selections},
        providerId: String(providerId ?? ''),
        poolId: String(poolId ?? ''),
        get provider() {
            return this.providers.find(size => String(size.id) === this.providerId) ?? null;
        },
        get pool() {
            return this.pools.find(pool => String(pool.id) === this.poolId) ?? null;
        },
        poolMatches(id) {
            const pool = this.pools.find(candidate => String(candidate.id) === String(id));
            if (!pool) return false;
            if (!this.providerId) return pool.provider_size_id == null;
            return this.provider && String(pool.provider_size_id ?? '') === this.providerId
                && pool.mode === this.provider.usage;
        },
        changeProvider(providerId, poolSelectionEnabled = true) {
            this.providerId = String(providerId);
            if (poolSelectionEnabled && this.poolId && !this.poolMatches(this.poolId)) this.poolId = '';
        },
        get selectedSizes() {
            const selected = [];
            for (const [environment, id] of Object.entries(this.selections)) {
                if (!id) continue;
                const size = this.sizes[environment]?.find(size => size.id === id);
                if (!size) return null;
                selected.push({environment, size});
            }
            return selected;
        },
        get totals() {
            if (!this.selectedSizes) return null;
            const result = {environments: 0, cpu_millis: 0, memory_mb: 0, disk_mb: 0};
            for (const {size} of this.selectedSizes) {
                if (!['cpu_millis', 'memory_mb', 'disk_mb'].every(field => Number.isInteger(size[field]) && size[field] >= 0)) return null;
                result.environments++;
                for (const field of ['cpu_millis', 'memory_mb', 'disk_mb']) result[field] += size[field];
            }
            return result;
        },
        get matchingPool() {
            return this.provider && this.pool && this.poolMatches(this.poolId);
        },
        serviceRows(size) {
            return Object.entries(size.allocation ?? {})
                .filter(([service, limits]) => service !== 'disk_mb' && (limits.cpu_millis > 0 || limits.memory_mb > 0))
                .map(([service, limits]) => ({service, ...limits}));
        },
    };
}

if (typeof window !== 'undefined') {
    window.hostingPlanSizing = hostingPlanSizing;
}
