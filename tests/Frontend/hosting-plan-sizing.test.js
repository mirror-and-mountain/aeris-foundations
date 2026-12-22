import assert from 'node:assert/strict';
import test from 'node:test';
import {hostingPlanSizing} from '../../resources/js/hosting-plan-sizing.js';

test('totals selected hosting allocations against the machine size', () => {
    const form = hostingPlanSizing({
        production: [{id: 'basic', cpu_millis: 500, memory_mb: 1024, disk_mb: 2048,
            allocation: {wordpress: {cpu_millis: 500, memory_mb: 1024}, editor: {cpu_millis: 0, memory_mb: 0}, disk_mb: 2048}}],
        staging: [{id: 'basic', cpu_millis: 300, memory_mb: 512, disk_mb: 0}],
    }, [{id: 5, usage: 'shared', cpu_cores: 1, memory_gb: 2}], [], {production: 'basic', staging: ''}, 5);
    assert.deepEqual(form.totals, {environments: 1, cpu_millis: 500, memory_mb: 1024, disk_mb: 2048});
    assert.deepEqual(form.serviceRows(form.selectedSizes[0].size), [{service: 'wordpress', cpu_millis: 500, memory_mb: 1024}]);
    form.selections.staging = 'basic';
    assert.deepEqual(form.totals, {environments: 2, cpu_millis: 800, memory_mb: 1536, disk_mb: 2048});
    assert.deepEqual(form.usable, {cpu_millis: 750, memory_mb: 1792});
    assert.equal(form.exceedsMachine, true);
    form.selections.staging = '';
    assert.equal(form.exceedsMachine, false);
});

test('finds the pool for the selected machine size in each location', () => {
    const form = hostingPlanSizing({}, [{id: 5, usage: 'shared'}, {id: 6, usage: 'dedicated'}], [
        {id: 7, provider_size_id: 5, location_id: 1},
        {id: 8, provider_size_id: 6, location_id: 2},
    ], {}, 5);
    assert.equal(form.poolIn(1)?.id, 7);
    assert.equal(form.poolIn(2), null);
    form.providerId = '6';
    assert.equal(form.poolIn(1), null);
    assert.equal(form.poolIn('2')?.id, 8);
});

test('does not present totals when a selected hosting size is missing or invalid', () => {
    const form = hostingPlanSizing({production: [{id: 'basic', cpu_millis: 100, memory_mb: 256, disk_mb: 0}]},
        [], [], {production: 'missing'}, '');
    assert.equal(form.totals, null);
    form.selections.production = 'basic';
    assert.equal(form.totals.memory_mb, 256);
    form.sizes.production[0].memory_mb = '256';
    assert.equal(form.totals, null);
});

test('new plans use an object for reactive environment selections', () => {
    const form = hostingPlanSizing({production: [{id: 'basic', cpu_millis: 100, memory_mb: 256, disk_mb: 0}]},
        [], [], [], '');
    assert.equal(Array.isArray(form.selections), false);
    form.selections.production = 'basic';
    assert.equal(form.totals.environments, 1);
});
