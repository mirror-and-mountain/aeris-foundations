export function provisioningProfiles(profiles) {
    return {
        profiles,
        add() {
            this.profiles.push({id: '', name: '', provider_size_id: '', system_disk_gb: 80,
                api_port: 8443, site_cpu_millis: '', site_memory_mb: '', site_disk_mb: '',
                provisioning_connector_id: ''});
        },
    };
}

if (typeof window !== 'undefined') {
    window.provisioningProfiles = provisioningProfiles;
}
