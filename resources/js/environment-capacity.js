/**
 * Add a worker's per-environment overhead to a hosting size.
 *
 * @param {{cpu_millis: number, memory_mb: number}} size Hosting size totals.
 * @param {{cpu_millis: number, memory_mb: number}} overhead Per-environment overhead.
 * @returns {{cpu_millis: number, memory_mb: number}} Total resources per environment.
 */
export function environmentCapacity(size, overhead) {
    return {
        cpu_millis: size.cpu_millis + overhead.cpu_millis,
        memory_mb: size.memory_mb + overhead.memory_mb,
    };
}

/**
 * Return the application container's effective limit after provisioning. Setup
 * only runs before the application starts, so the worker gives setup's share to it.
 *
 * @param {Object<string, {cpu_millis: number, memory_mb: number}>|undefined} allocation Per-container limits.
 * @returns {{cpu_millis: number, memory_mb: number}|null} Combined limit, or null when either limit is missing.
 */
export function applicationRuntimeLimit(allocation) {
    const app = allocation?.app;
    const setup = allocation?.setup;
    if (!app || !setup) return null;
    const result = {
        cpu_millis: Number(app.cpu_millis) + Number(setup.cpu_millis),
        memory_mb: Number(app.memory_mb) + Number(setup.memory_mb),
    };
    return Object.values(result).every(Number.isSafeInteger) ? result : null;
}
