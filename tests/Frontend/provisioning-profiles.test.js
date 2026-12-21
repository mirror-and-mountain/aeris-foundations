import test from 'node:test';
import assert from 'node:assert/strict';
import {provisioningProfiles, suggestedAllowances} from '../../resources/js/provisioning-profiles.js';

test('machine size suggestions leave the recommended host headroom', () => {
    assert.deepEqual(suggestedAllowances({cpu_cores: 4, memory_gb: 8, storage_gb: 125}), {
        system_disk_gb: 125, site_cpu_millis: 3600, site_memory_mb: 7372, site_disk_mb: 93750,
    });
    assert.deepEqual(suggestedAllowances({cpu_cores: 1, memory_gb: 1, storage_gb: 40}), {
        system_disk_gb: 40, site_cpu_millis: 750, site_memory_mb: 768, site_disk_mb: 20000,
    });
    assert.equal(suggestedAllowances({cpu_cores: 1, memory_gb: 1, storage_gb: 20}).site_disk_mb, '');
    assert.equal(suggestedAllowances({cpu_cores: 1, memory_gb: 1, storage_gb: 5}).system_disk_gb, '');
    assert.equal(suggestedAllowances(null), null);
});

test('changing a new profile machine size replaces allowances and clears unsuitable ones', () => {
    const form = provisioningProfiles([], [
        {id: 1, cpu_cores: 4, memory_gb: 8, storage_gb: 125},
        {id: 2, cpu_cores: 2, memory_gb: 4, storage_gb: 20},
    ]);
    form.add();
    const profile = form.profiles[0];
    profile.provider_size_id = '1';
    form.changeSize(profile);
    assert.equal(profile.system_disk_gb, 125);
    assert.equal(profile.site_cpu_millis, 3600);
    assert.equal(profile.site_memory_mb, 7372);
    assert.equal(profile.site_disk_mb, 93750);
    assert.equal(profile.api_port, 8443);

    profile.provider_size_id = '2';
    form.changeSize(profile);
    assert.equal(profile.system_disk_gb, 20);
    assert.equal(profile.site_cpu_millis, 1750);
    assert.equal(profile.site_memory_mb, 3686);
    assert.equal(profile.site_disk_mb, '');

    profile.provider_size_id = '';
    form.changeSize(profile);
    assert.equal(profile.system_disk_gb, 20);
});

test('existing profiles keep saved allowances when their machine size changes', () => {
    const saved = {id: 7, name: 'Saved', provider_size_id: '1', system_disk_gb: 125, api_port: 8443,
        site_cpu_millis: 3000, site_memory_mb: 6000, site_disk_mb: 90000, provisioning_connector_id: ''};
    const form = provisioningProfiles([saved], [{id: 2, cpu_cores: 2, memory_gb: 4, storage_gb: 60}]);
    saved.provider_size_id = '2';
    form.changeSize(saved);
    assert.deepEqual([saved.system_disk_gb, saved.site_cpu_millis, saved.site_memory_mb, saved.site_disk_mb],
        [125, 3000, 6000, 90000]);
});
