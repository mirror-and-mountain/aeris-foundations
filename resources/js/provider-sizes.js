export function providerSizes(sizes, hostingSizes) {
    const normalize = size => ({
        ...size,
        hosting_size_limits: Object.fromEntries(Object.entries(hostingSizes).map(([environment, options]) => [
            environment,
            Object.fromEntries(options.map(option => [option.id, size.hosting_size_limits?.[environment]?.[option.id] ?? 0])),
        ])),
    });
    return {
        sizes: sizes.map(normalize),
        hostingSizes,
        policy(size) {
            const enabled = Object.values(size.hosting_size_limits).some(limits =>
                Object.values(limits).some(limit => Number(limit) > 0));
            if (!enabled) return '{}';
            return JSON.stringify(Object.fromEntries(Object.entries(this.hostingSizes).map(([environment, options]) => [
                environment,
                Object.fromEntries(options.map(option => [option.id, {
                    max_environments: Number(size.hosting_size_limits[environment][option.id] || 0),
                    resources: option.allocation,
                }])),
            ])), null, 2);
        },
        add() {
            this.sizes.push(normalize({
                id: '', provider: '', name: '', package_id: '', memory_gb: '', cpu_cores: '',
                storage_gb: '', usage: 'shared', max_environments: '', monthly_cost: '',
                monthly_price: '', yearly_price: '', max_development_environments: 0,
                max_staging_environments: 0, max_production_environments: 0,
            }));
        },
    };
}

if (typeof window !== 'undefined') {
    window.providerSizes = providerSizes;
}
