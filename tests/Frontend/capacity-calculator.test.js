import assert from 'node:assert/strict';
import test from 'node:test';
import {capacityCalculator} from '../../resources/js/capacity-calculator.js';
import {usableCapacity} from '../../resources/js/provider-sizes.js';

globalThis.window = {};
const {environmentSizeCatalog} = await import('../../resources/js/resource-plans.js');

const sizes = {
    production: [{id: 'standard', cpu_millis: 2000, memory_mb: 2048, disk_mb: 0}],
    staging: [{id: 'basic', cpu_millis: 1100, memory_mb: 1792, disk_mb: 0}],
    development: [{id: 'standard', cpu_millis: 2750, memory_mb: 3072, disk_mb: 0}],
};

const referenceWorker = budget => ({
    configured: true, budget, disk_quota_supported: true, disk_budget_mb: 100000,
    new_environment_overhead: {cpu_millis: 100, memory_mb: 64},
});

const referenceCatalog = worker => {
    const catalog = environmentSizeCatalog(sizes, {worker}, {});
    catalog.referenceWorker = 'worker';
    return catalog;
};

test('calculates the complete plan, DNS, worker headroom, and host capacity', () => {
    const form = capacityCalculator(sizes);
    form.selections = {production: 'standard', staging: 'basic', development: 'standard'};
    assert.deepEqual(form.result, {
        demand: {cpu_millis: 6150, memory_mb: 7104},
        budget: {cpu_millis: 6834, memory_mb: 7894},
        machine: {cpu_cores: 8, memory_gb: 9},
        application: [],
    });
    const usable = usableCapacity(form.result.machine);
    assert.ok(usable.cpu_millis >= form.result.budget.cpu_millis);
    assert.ok(usable.memory_mb >= form.result.budget.memory_mb);
    form.portal = true;
    assert.deepEqual(form.result.machine, {cpu_cores: 9, memory_gb: 10});
    assert.deepEqual(form.result.budget, {cpu_millis: 6834, memory_mb: 7894});
    const sharedHost = usableCapacity(form.result.machine);
    assert.ok(sharedHost.cpu_millis >= form.result.budget.cpu_millis + 500);
    assert.ok(sharedHost.memory_mb >= form.result.budget.memory_mb + 1024);
});

test('shared plans multiply every selected environment and its DNS overhead', () => {
    const form = capacityCalculator(sizes);
    form.mode = 'shared';
    form.plans = 2;
    form.selections.production = 'standard';
    form.selections.staging = 'basic';
    assert.deepEqual(form.result.demand, {cpu_millis: 6600, memory_mb: 7936});
    assert.deepEqual(form.result.budget, {cpu_millis: 7334, memory_mb: 8818});
    form.mode = 'dedicated';
    assert.deepEqual(form.result.demand, {cpu_millis: 3300, memory_mb: 3968});
});

test('shows WordPress with the setup limit it receives after provisioning', () => {
    const allocation = {
        app: {cpu_millis: 500, memory_mb: 512}, database: {cpu_millis: 250, memory_mb: 512},
        setup: {cpu_millis: 250, memory_mb: 512}, ssh: {cpu_millis: 100, memory_mb: 256},
    };
    const form = capacityCalculator({
        production: [{id: 'basic', name: 'Basic', cpu_millis: 1100, memory_mb: 1792, disk_mb: 0, allocation}],
        staging: [{id: 'legacy', name: 'Legacy', cpu_millis: 1100, memory_mb: 1792, disk_mb: 0}],
        development: [],
    });
    form.selections = {production: 'basic', staging: 'legacy', development: ''};
    assert.deepEqual(form.result.application, [{environment: 'production', name: 'Basic', cpu_millis: 750, memory_mb: 1024}]);
    assert.deepEqual(form.result.demand, {cpu_millis: 2400, memory_mb: 3712});
});

test('does not recommend a machine for missing or invalid input', () => {
    const form = capacityCalculator(sizes);
    assert.equal(form.result, null);
    form.selections.production = 'missing';
    assert.equal(form.result, null);
    form.selections.production = 'standard';
    form.mode = 'shared';
    for (const invalid of ['', 0, -1, 1.5, 1001]) {
        form.plans = invalid;
        assert.equal(form.result, null);
    }
    form.plans = 1;
    assert.ok(form.result);
});

test('recommended budgets fit the selected number in the reference worker estimates', () => {
    for (const [environment, [size]] of Object.entries(sizes)) {
        for (const count of [1, 2, 10, 1000]) {
            const form = capacityCalculator(sizes);
            form.mode = 'shared';
            form.plans = count;
            form.selections[environment] = size.id;
            const {budget} = form.result;
            const catalog = referenceCatalog(referenceWorker(budget));
            const expected = Math.min(
                Math.floor(budget.cpu_millis / (size.cpu_millis + 100)),
                Math.floor(budget.memory_mb / (size.memory_mb + 64)),
            );
            assert.equal(catalog.estimate(size, environment), expected);
            assert.ok(expected >= count);
        }
    }
});

test('mixed plans fit together, while reference estimates treat each size independently', () => {
    const form = capacityCalculator(sizes);
    form.mode = 'shared';
    form.plans = 2;
    form.selections = {production: 'standard', staging: 'basic', development: 'standard'};
    const {budget, demand} = form.result;
    const worker = referenceWorker(budget);
    const catalog = referenceCatalog(worker);
    assert.ok(budget.cpu_millis >= demand.cpu_millis);
    assert.ok(budget.memory_mb >= demand.memory_mb);
    for (const [environment, [size]] of Object.entries(sizes)) {
        assert.ok(catalog.estimate(size, environment) > form.plans);
    }

    worker.environment_limit_supported = true;
    worker.max_environments = 1;
    assert.equal(catalog.estimate(sizes.production[0], 'production'), 1);
    worker.environment_limit_supported = false;
    worker.disk_budget_mb = 100;
    assert.equal(catalog.estimate({...sizes.production[0], disk_mb: 100}, 'production'), 1);
});

test('reference worker estimates use the reported overhead rather than the calculator assumption', () => {
    const form = capacityCalculator(sizes);
    form.selections.production = 'standard';
    const worker = referenceWorker(form.result.budget);
    const catalog = referenceCatalog(worker);
    assert.equal(catalog.estimate(sizes.production[0], 'production'), 1);
    worker.new_environment_overhead = {cpu_millis: 500, memory_mb: 500};
    assert.equal(catalog.estimate(sizes.production[0], 'production'), 0);
    worker.new_environment_overhead = {cpu_millis: 0, memory_mb: 0};
    assert.equal(catalog.estimate(sizes.production[0], 'production'), 1);
});
