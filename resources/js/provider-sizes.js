/**
 * Calculate the CPU and memory left for sites after the recommended host reserve.
 *
 * The host keeps at least 10% of the machine, and at least 250
 * millicores and 256 MiB. Mirrors ProviderSize::usableFor().
 *
 * @param {{cpu_cores: number|string, memory_gb: number|string}|null} size Machine size.
 * @returns {{cpu_millis: number, memory_mb: number}|null} Null until both values are positive whole numbers.
 */
export function usableCapacity(size) {
    const cores = Number(size?.cpu_cores);
    const memoryGb = Number(size?.memory_gb);
    if (!Number.isInteger(cores) || !Number.isInteger(memoryGb) || cores < 1 || memoryGb < 1) return null;
    const cpu = cores * 1000;
    const memory = memoryGb * 1024;

    return {
        cpu_millis: Math.max(0, cpu - Math.max(250, Math.floor(cpu / 10))),
        memory_mb: Math.max(0, memory - Math.max(256, Math.floor(memory / 10))),
    };
}

/**
 * Estimate how many environments of one hosting size fit within a usable budget.
 *
 * @param {{cpu_millis: number, memory_mb: number}|null} usable Usable machine capacity.
 * @param {{cpu_millis: number, memory_mb: number}} hostingSize Hosting size totals.
 * @returns {number|null} Null when the estimate cannot be calculated.
 */
export function environmentsThatFit(usable, hostingSize) {
    const cpu = Number(hostingSize?.cpu_millis);
    const memory = Number(hostingSize?.memory_mb);
    if (!usable || !(cpu > 0) || !(memory > 0)) return null;

    return Math.min(Math.floor(usable.cpu_millis / cpu), Math.floor(usable.memory_mb / memory));
}

/**
 * Manage the editable provider machine size catalog.
 *
 * @param {Array<object>} sizes Saved or submitted machine sizes.
 * @param {Object<string, Array<object>>} hostingSizes Hosting sizes keyed by environment type.
 * @returns {object}
 */
export function providerSizes(sizes, hostingSizes) {
    return {
        sizes,
        hostingSizes,
        usable(size) {
            return usableCapacity(size);
        },
        fits(size, hostingSize) {
            return environmentsThatFit(usableCapacity(size), hostingSize);
        },
        add() {
            this.sizes.push({
                id: '', provider: '', name: '', package_id: '', memory_gb: '', cpu_cores: '',
                storage_gb: '', usage: 'shared', max_development_environments: 0,
                max_staging_environments: 0, max_production_environments: 0,
            });
        },
    };
}

if (typeof window !== 'undefined') {
    window.providerSizes = providerSizes;
}
