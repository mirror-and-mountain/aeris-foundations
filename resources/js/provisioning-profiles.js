/**
 * Suggest site allowances for a machine size after the recommended host headroom.
 *
 * CPU and memory reserve at least 10% of the machine (rounded up), and at least
 * 250 millicores and 256 MiB. The site disk reserves 25% of the system disk,
 * with at least 20 GB, for the OS, images, logs and backup work.
 *
 * @param {{cpu_cores: number, memory_gb: number, storage_gb: number}|null} size
 * @returns {{system_disk_gb: number|string, site_cpu_millis: number|string, site_memory_mb: number|string, site_disk_mb: number|string}|null}
 */
export function suggestedAllowances(size) {
    if (!size) return null;
    const cpu = Number(size.cpu_cores) * 1000;
    const memory = Number(size.memory_gb) * 1024;
    const disk = Number(size.storage_gb);
    const positive = value => Number.isInteger(value) && value > 0 ? value : '';
    const systemDisk = Number.isInteger(disk) && disk >= 10 && disk <= 1000000 ? disk : '';
    const diskMb = systemDisk === '' ? 0 : systemDisk * 1000;

    return {
        system_disk_gb: systemDisk,
        site_cpu_millis: positive(cpu - Math.max(250, Math.ceil(cpu / 10))),
        site_memory_mb: positive(memory - Math.max(256, Math.ceil(memory / 10))),
        site_disk_mb: positive(diskMb - Math.max(20000, Math.ceil(diskMb / 4))),
    };
}

/**
 * Manage editable provisioning profiles; only new profiles take machine-size suggestions.
 *
 * @param {Array<object>} profiles Existing or submitted profiles.
 * @param {Array<{id: number, cpu_cores: number, memory_gb: number, storage_gb: number}>} sizes Provider machine sizes.
 * @returns {object}
 */
export function provisioningProfiles(profiles, sizes = []) {
    return {
        profiles,
        sizes,
        add() {
            this.profiles.push({id: '', name: '', provider_size_id: '', system_disk_gb: 80,
                api_port: 8443, site_cpu_millis: '', site_memory_mb: '', site_disk_mb: '',
                provisioning_connector_id: ''});
        },
        changeSize(profile) {
            if (profile.id !== '' && profile.id !== null && profile.id !== undefined) return;
            const size = this.sizes.find(item => String(item.id) === String(profile.provider_size_id)) ?? null;
            const suggestion = suggestedAllowances(size);
            if (suggestion) Object.assign(profile, suggestion);
        },
    };
}

if (typeof window !== 'undefined') {
    window.provisioningProfiles = provisioningProfiles;
}
