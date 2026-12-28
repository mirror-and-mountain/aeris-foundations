import {usableCapacity} from './provider-sizes.js';
import {applicationRuntimeLimit} from './environment-capacity.js';

export function hostingPlanSizing(sizes, providers, pools, selections, providerId) {
    return {
        sizes, providers, pools, selections: {...selections},
        providerId: String(providerId ?? ''),
        get provider() {
            return this.providers.find(size => String(size.id) === this.providerId) ?? null;
        },
        poolIn(locationId) {
            return this.pools.find(pool => String(pool.provider_size_id) === this.providerId
                && String(pool.location_id) === String(locationId)) ?? null;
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
        get usable() {
            return usableCapacity(this.provider);
        },
        get exceedsMachine() {
            return Boolean(this.usable && this.totals
                && (this.totals.cpu_millis > this.usable.cpu_millis || this.totals.memory_mb > this.usable.memory_mb));
        },
        serviceRows(size) {
            return Object.entries(size.allocation ?? {})
                .filter(([service, limits]) => service !== 'disk_mb' && (limits.cpu_millis > 0 || limits.memory_mb > 0))
                .map(([service, limits]) => ({service, ...limits}));
        },
        applicationRuntime(size) {
            return applicationRuntimeLimit(size.allocation);
        },
    };
}

if (typeof window !== 'undefined') {
    window.hostingPlanSizing = hostingPlanSizing;
}
