import assert from 'node:assert/strict';
import test from 'node:test';
import {hostingPlanSizing} from '../../resources/js/hosting-plan-sizing.js';

test('maps selected hosting allocations to a matching provider pool', () => {
    const form = hostingPlanSizing({
        production: [{id: 'basic', cpu_millis: 500, memory_mb: 1024, disk_mb: 2048,
            allocation: {wordpress: {cpu_millis: 500, memory_mb: 1024}, dev_tools: {cpu_millis: 0, memory_mb: 0}, disk_mb: 2048}}],
        staging: [{id: 'basic', cpu_millis: 300, memory_mb: 512, disk_mb: 0}],
    }, [{id: 5, usage: 'shared', max_environments: 3}], [
        {id: 7, provider_size_id: 5, mode: 'shared'},
        {id: 8, provider_size_id: 5, mode: 'dedicated-site'},
    ], {production: 'basic', staging: ''}, 5, 7);
    assert.deepEqual(form.totals, {environments: 1, cpu_millis: 500, memory_mb: 1024, disk_mb: 2048});
    assert.equal(form.matchingPool, true);
    assert.deepEqual(form.serviceRows(form.selectedSizes[0].size), [{service: 'wordpress', cpu_millis: 500, memory_mb: 1024}]);
    form.selections.staging = 'basic';
    assert.deepEqual(form.totals, {environments: 2, cpu_millis: 800, memory_mb: 1536, disk_mb: 2048});
    form.poolId = '8';
    assert.equal(form.matchingPool, false);
    form.providerId = '';
    assert.equal(form.matchingPool, null);
});

test('changing provider clears an incompatible pool and keeps only matching choices', () => {
    const form = hostingPlanSizing({}, [{id: 5, usage: 'shared'}, {id: 6, usage: 'dedicated-site'}], [
        {id: 7, provider_size_id: 5, mode: 'shared'},
        {id: 8, provider_size_id: 6, mode: 'dedicated-site'},
        {id: 9, provider_size_id: null, mode: 'shared'},
    ], {}, 5, 7);
    assert.equal(form.poolMatches(7), true);
    assert.equal(form.poolMatches(8), false);
    form.changeProvider('6');
    assert.equal(form.poolId, '');
    assert.equal(form.poolMatches(8), true);
    form.poolId = '8';
    form.changeProvider('');
    assert.equal(form.poolId, '');
    assert.equal(form.poolMatches(9), true);
    assert.equal(form.poolMatches(8), false);
});

test('preserves the retained pool when pool policies are disabled', () => {
    const form = hostingPlanSizing({}, [{id: 5, usage: 'shared'}, {id: 6, usage: 'dedicated-site'}],
        [{id: 7, provider_size_id: 5, mode: 'shared'}], {}, 5, 7);
    form.changeProvider('6', false);
    assert.equal(form.poolId, '7');
    assert.equal(form.poolMatches(7), false);
});

test('does not present totals when a selected hosting size is missing or invalid', () => {
    const form = hostingPlanSizing({production: [{id: 'basic', cpu_millis: 100, memory_mb: 256, disk_mb: 0}]},
        [], [], {production: 'missing'}, '', '');
    assert.equal(form.totals, null);
    form.selections.production = 'basic';
    assert.equal(form.totals.memory_mb, 256);
    form.sizes.production[0].memory_mb = '256';
    assert.equal(form.totals, null);
});

test('new plans use an object for reactive environment selections', () => {
    const form = hostingPlanSizing({production: [{id: 'basic', cpu_millis: 100, memory_mb: 256, disk_mb: 0}]},
        [], [], [], '', '');
    assert.equal(Array.isArray(form.selections), false);
    form.selections.production = 'basic';
    assert.equal(form.totals.environments, 1);
});
