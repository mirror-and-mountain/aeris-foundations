import assert from 'node:assert/strict';
import test from 'node:test';

globalThis.window = {location: {href: 'http://localhost/site'}, addEventListener() {}, removeEventListener() {}};
const {siteResourcePlan, siteMigrationResources, environmentResourceAllocation, portalSizePicker, environmentSizeCatalog} = await import('../../resources/js/resource-plans.js');
const {providerSizes, usableCapacity, environmentsThatFit} = await import('../../resources/js/provider-sizes.js');

const standardPlan = () => Object.fromEntries(['development', 'staging', 'production'].map(name => [name, {
    ...Object.fromEntries(['app', 'database', 'setup', 'ssh', 'editor', 'test_db'].map(service => {
        const unused = name !== 'development' && ['editor', 'test_db'].includes(service);
        const small = ['ssh', 'test_db'].includes(service);
        return [service, {cpu_millis: unused ? 0 : small ? 250 : 500, memory_mb: unused ? 0 : small ? 256 : 512}];
    })),
    disk_mb: 0,
}]));

test('provider capacity reserves host overhead and estimates fitting environments', () => {
    assert.deepEqual(usableCapacity({cpu_cores: 4, memory_gb: 8}), {cpu_millis: 3600, memory_mb: 7373});
    assert.deepEqual(usableCapacity({cpu_cores: '1', memory_gb: '1'}), {cpu_millis: 750, memory_mb: 768});
    assert.equal(usableCapacity({cpu_cores: 0, memory_gb: 8}), null);
    assert.equal(usableCapacity({cpu_cores: 1.5, memory_gb: 8}), null);
    assert.equal(environmentsThatFit({cpu_millis: 3600, memory_mb: 7373}, {cpu_millis: 1000, memory_mb: 1024}), 3);
    assert.equal(environmentsThatFit({cpu_millis: 3600, memory_mb: 7373}, {cpu_millis: 500, memory_mb: 2048}), 3);
    assert.equal(environmentsThatFit(null, {cpu_millis: 500, memory_mb: 512}), null);
    const editor = providerSizes([{id: 1, cpu_cores: 4, memory_gb: 8}], {});
    assert.equal(editor.fits(editor.sizes[0], {cpu_millis: 1200, memory_mb: 512}), 3);
    editor.add();
    assert.equal(editor.usable(editor.sizes[1]), null);
    assert.equal('max_environments' in editor.sizes[1], false);
});

const capacity = () => ({
    configured: true, environment_reservations: true, full_site_reservations: false, hybrid_reservations: true, sites_remaining: 1, sites_reserved: 0, site_limit: 1, legacy_sites: 0,
    budget: {cpu_millis: 2500, memory_mb: 2560}, remaining: {cpu_millis: 2500, memory_mb: 2560},
    disk_quota_supported: false, disk_remaining_mb: 0,
});
const copy = {
    failed: 'load failed', 'invalid-response': 'invalid response', 'invalid-plan': 'invalid plan', 'choose-size': 'choose size',
    'over-capacity': 'over capacity', 'site-limit': 'no slots', 'environment-limit': 'no environment slots', 'quota-unavailable': 'no quotas', unconfigured: 'no budget',
    'capacity-fits': 'all three fit', 'capacity-unknown': 'capacity unknown', 'select-worker': 'select worker', checking: 'checking',
    'capacity-adjusted': 'reduced limits applied', 'capacity-adjustable': 'apply suggested limits',
    'capacity-manual': 'custom limits allowed with a warning', 'capacity-custom': 'custom limits fit with a warning',
    'capacity-smaller': 'smaller than recommended',
    'minimum-capacity': 'below allowed minimum',
    'resize-checking': 'checking resize', 'resize-capacity': 'above available capacity', 'disk-change': 'storage migration required',
    'resize-overhead-unavailable': 'update worker for overhead',
    'resize-size-mismatch': 'select a matching size',
    profiles: {
        custom: 'Custom limits', invalid: 'invalid profiles', fits: 'fits CPU/RAM', 'too-large': 'too large',
        'funded-limit': 'above reserved limits', 'within-allowance': 'within allowance', 'above-allowance': 'above allowance',
        lightweight: {label: 'Lightweight'}, standard: {label: 'Standard'}, expanded: {label: 'Expanded'},
    },
};
const profiles = () => {
    const standard = standardPlan();
    const lightweight = standardPlan();
    const expanded = standardPlan();
    const floors = {
        app: [100, 256], database: [100, 256], setup: [100, 512], ssh: [25, 64],
        editor: [100, 512], test_db: [50, 256],
    };
    for (const name of Object.keys(standard)) {
        for (const service of Object.keys(floors)) {
            lightweight[name][service].cpu_millis = Math.min(standard[name][service].cpu_millis, floors[service][0]);
            lightweight[name][service].memory_mb = Math.min(standard[name][service].memory_mb, floors[service][1]);
            expanded[name][service].cpu_millis *= 2;
            expanded[name][service].memory_mb *= 2;
        }
    }
    return {lightweight, standard, expanded};
};
const state = () => siteResourcePlan({one: '/one', two: '/two'}, standardPlan(), false, copy, profiles());
const response = (body, status = 200) => new Response(JSON.stringify(body.capacity && !('profiles' in body)
    ? {...body, profiles: profiles()} : body), {status, headers: {'Content-Type': 'application/json'}});

test('size estimates use total worker allowance and enforced disk quotas, not remaining capacity', () => {
    const sizes = {development: [{id: 'basic', name: 'Basic', cpu_millis: 500, memory_mb: 1000, disk_mb: 0}]};
    const worker = {...capacity(), budget: {cpu_millis: 4000, memory_mb: 6000}, remaining: {cpu_millis: 0, memory_mb: 0},
        disk_quota_supported: true, disk_budget_mb: 2000, new_environment_overhead: {cpu_millis: 0, memory_mb: 0}};
    const catalog = environmentSizeCatalog(sizes, {one: worker}, {'select-worker': 'select worker', unverified: 'unverified', 'quota-unavailable': 'no quotas'});
    assert.equal(catalog.estimate(sizes.development[0]), 'select worker');
    catalog.referenceWorker = 'one';
    assert.equal(catalog.estimate(sizes.development[0]), 6);
    sizes.development[0].disk_mb = 500;
    assert.equal(catalog.estimate(sizes.development[0]), 4);
    worker.disk_quota_supported = false;
    assert.equal(catalog.estimate(sizes.development[0]), 'no quotas');
    sizes.development[0].disk_mb = 0;
    worker.environment_limit_supported = true;
    worker.max_environments = 4;
    worker.environment_type_limits_supported = true;
    worker.environment_type_limits = {development: 2};
    assert.equal(catalog.estimate(sizes.development[0], 'development'), 2);
    worker.environment_type_limits.development = 0;
    assert.equal(catalog.estimate(sizes.development[0], 'development'), 4);
    catalog.add('development');
    assert.equal(sizes.development.length, 2);
});

test('size estimates include reported overhead and require it to be known', () => {
    const size = {id: 'basic', cpu_millis: 475, memory_mb: 1536, disk_mb: 0};
    const worker = {...capacity(), budget: {cpu_millis: 1000, memory_mb: 1599},
        new_environment_overhead: {cpu_millis: 100, memory_mb: 64}};
    const catalog = environmentSizeCatalog({production: [size]}, {one: worker},
        {'select-worker': 'select worker', unverified: 'unverified', 'overhead-unknown': 'overhead unknown'});
    catalog.referenceWorker = 'one';
    assert.equal(catalog.estimate(size, 'production'), 0);
    worker.budget.memory_mb = 1600;
    assert.equal(catalog.estimate(size, 'production'), 1);
    worker.budget.cpu_millis = 574;
    assert.equal(catalog.estimate(size, 'production'), 0);
    worker.budget = {cpu_millis: 2000, memory_mb: 3200};
    assert.equal(catalog.estimate(size, 'production'), 2);
    worker.budget.memory_mb--;
    assert.equal(catalog.estimate(size, 'production'), 1);
    worker.budget = {cpu_millis: 1000, memory_mb: 1600};
    worker.new_environment_overhead = {cpu_millis: 0, memory_mb: 0};
    assert.equal(catalog.estimate(size, 'production'), 1);
    delete worker.new_environment_overhead;
    assert.equal(catalog.estimate(size, 'production'), 'overhead unknown');
    worker.new_environment_overhead = {cpu_millis: -1, memory_mb: 64};
    assert.equal(catalog.estimate(size, 'production'), 'overhead unknown');
});

test('configured container limits replace read-only totals only when applied', () => {
    const allocation = standardPlan().development;
    const sizes = {development: [{id: 'basic', name: 'Basic', cpu_millis: 1, memory_mb: 1, disk_mb: 0, allocation}]};
    const catalog = environmentSizeCatalog(sizes, {}, {}, {development: standardPlan().development});
    catalog.init();
    const size = sizes.development[0];
    assert.deepEqual([size.cpu_millis, size.memory_mb], [2500, 2560]);
    catalog.configure(size, 'development');
    catalog.configuring.allocation.ssh.memory_mb = 1024;
    assert.equal(catalog.configuringTotals.memory_mb, 3328);
    assert.equal(size.allocation.ssh.memory_mb, 256);
    catalog.configuring = null;
    assert.equal(size.memory_mb, 2560);
    catalog.configure(size, 'development');
    catalog.configuring.allocation.ssh.memory_mb = 15;
    assert.equal(catalog.saveConfiguration(), false);
    catalog.configuring.allocation.ssh.memory_mb = '';
    assert.equal(catalog.configuringValid, false);
    catalog.configuring.allocation.ssh.memory_mb = 1024;
    assert.equal(catalog.saveConfiguration(), true);
    assert.equal(catalog.configuring, null);
    assert.deepEqual([size.cpu_millis, size.memory_mb, size.allocation.ssh.memory_mb], [2500, 3328, 1024]);
    catalog.add('development');
    assert.deepEqual([sizes.development[1].cpu_millis, sizes.development[1].memory_mb], [2500, 2560]);
});

test('new sizes can initialize from reactive allocation defaults without sharing limits', () => {
    const defaults = new Proxy(standardPlan().development, {});
    const sizes = {development: []};
    const catalog = environmentSizeCatalog(sizes, {}, {}, {development: defaults});

    catalog.add('development');
    catalog.add('development');
    sizes.development[0].allocation.ssh.memory_mb = 1024;
    assert.equal(sizes.development[1].allocation.ssh.memory_mb, 256);
    assert.equal(defaults.ssh.memory_mb, 256);
});

test('portal sizes require a worker capacity check and retain their disk allocation', async t => {
    const allocation = profiles().lightweight.development;
    allocation.disk_mb = 100;
    const picker = portalSizePicker({development: [{id: 'small', allocation}]}, standardPlan(), {one: '/one'}, false, copy);
    const worker = {value: ''};
    picker.form = {querySelector: selector => selector.includes('worker') ? worker : null};
    picker.selected = 'small';
    await picker.choose();
    assert.equal(picker.problem, 'select worker');
    assert.equal(picker.plan.development.disk_mb, 100);
    worker.value = 'one';
    t.mock.method(globalThis, 'fetch', async () => response({capacity: {...capacity(), disk_quota_supported: true, disk_remaining_mb: 100}}));
    await picker.loadCapacity();
    assert.equal(picker.ready, true);
    picker.capacity.disk_remaining_mb = 99;
    assert.equal(picker.problem, 'over capacity');
    picker.capacity.disk_quota_supported = false;
    assert.equal(picker.problem, 'no quotas');
});

test('stale portal capacity responses cannot enable a different worker', async t => {
    const allocation = profiles().lightweight.development;
    const picker = portalSizePicker({development: [{id: 'small', allocation}]}, standardPlan(), {one: '/one', two: '/two'}, false, copy);
    const worker = {value: 'one'};
    picker.form = {querySelector: selector => selector.includes('worker') ? worker : null};
    picker.selected = 'small';
    let resolve;
    t.mock.method(globalThis, 'fetch', url => url.pathname === '/one'
        ? new Promise(done => { resolve = done; })
        : Promise.resolve(response({capacity: {...capacity(), remaining: {cpu_millis: 0, memory_mb: 0}}})));
    const first = picker.loadCapacity();
    worker.value = 'two';
    await picker.loadCapacity();
    resolve(response({capacity: capacity()}));
    await first;
    assert.equal(picker.problem, 'over capacity');
    assert.equal(picker.ready, false);
});

test('worker and environment changes update the reactive picker state', async t => {
    const allocation = profiles().lightweight.development;
    const picker = portalSizePicker({development: [{id: 'basic', allocation}]}, standardPlan(), {one: '/one'}, false, copy);
    const worker = {value: ''}, environment = {value: 'development'};
    let listener;
    const form = {
        querySelector: selector => selector.includes('worker') ? worker : environment,
        addEventListener: (_, callback) => { listener = callback; },
        removeEventListener() {},
    };
    picker.$el = {closest: () => form};
    picker.init();
    picker.selected = 'basic';
    await picker.choose();
    assert.equal(picker.problem, 'select worker');
    t.mock.method(globalThis, 'fetch', async () => response({capacity: capacity()}));
    worker.value = 'one';
    await listener({target: {matches: selector => selector.includes('worker_connection_id')}});
    assert.equal(picker.selectedWorkerId, 'one');
    assert.equal(picker.ready, true);
    environment.value = 'staging';
    await listener({target: {matches: selector => selector.includes('environment')}});
    assert.equal(picker.selectedEnvironmentName, 'staging');
    assert.equal(picker.selected, '');
    assert.equal(picker.ready, false);
});

test('a remote fresh environment depends on resources rather than site slots', async t => {
    const named = Object.fromEntries(Object.entries(profiles()).map(([name, plan]) => [name, plan.staging]));
    const create = environmentResourceAllocation(named, standardPlan().staging, 'staging', '/capacity', copy, false);
    t.mock.method(globalThis, 'fetch', async () => response({
        capacity: {...capacity(), sites_remaining: 0, sites_reserved: 1}, profiles: named, new_site: true,
    }));
    await create.loadCapacity();
    create.applyProfile(0);
    assert.equal(create.allowanceProblem, '');
    assert.equal(create.profileAvailable(0), true);
});

test('a resize applies the chosen size and rejects later mismatched edits', () => {
    const allocation = profiles().lightweight.development;
    const sizes = [{id: 'small', name: 'Small', allocation}];
    const editor = environmentResourceAllocation(profiles(), standardPlan().development, 'development', '/capacity', copy, true, sizes);
    editor.selectedSize = 'small';
    editor.selectHostingSize();
    assert.deepEqual(editor.plan.development, allocation);
    assert.equal(editor.selectedSizeMatches, true);
    editor.plan.development.ssh.memory_mb += 64;
    assert.equal(editor.selectedSizeMatches, false);
    assert.notEqual(sizes[0].allocation.ssh.memory_mb, editor.plan.development.ssh.memory_mb);
    editor.selectedSize = '';
    assert.equal(editor.selectedSizeMatches, true);
});

test('three discrete site profiles replace all CPU/RAM limits but preserve each disk choice', () => {
    const form = state();
    form.capacity = capacity();
    form.capacity.disk_quota_supported = true;
    form.capacity.disk_remaining_mb = 900;
    for (const [index, name] of Object.keys(form.plan).entries()) form.plan[name].disk_mb = (index + 1) * 100;
    for (const index of [0, 1, 2]) {
        form.applyProfile(index);
        const expected = Object.values(profiles())[index];
        for (const name of Object.keys(expected)) expected[name].disk_mb = form.plan[name].disk_mb;
        assert.deepEqual(form.plan, expected);
        assert.equal(form.profileIndex(), index);
        assert.equal(form.edited, true);
        assert.equal(form.total().disk_mb, 600);
    }
    assert.equal(form.profileAvailable(2), false);
    assert.equal(form.canSubmit, false);
    form.capacity.sites_remaining = 0;
    form.applyProfile(0);
    assert.equal(form.canSubmit, true);
    form.capacity.sites_remaining = 1;
    assert.equal(form.canSubmit, true);
    form.plan.development.app.cpu_millis++;
    assert.equal(form.profileIndex(), -1);
    assert.equal(form.profileLabel(), 'Custom limits');
});

test('worker refreshes do not silently apply suggested limits or replace a selection', async t => {
    const form = state();
    const suggestion = standardPlan();
    suggestion.development.app.memory_mb--;
    t.mock.method(globalThis, 'fetch', async () => response({capacity: capacity(), suggested_plan: suggestion}));
    form.workerSelect = {value: 'one'};
    await form.loadCapacity();
    assert.deepEqual(form.plan, standardPlan());
    form.applyProfile(0);
    const selected = structuredClone(form.plan);
    form.workerSelect.value = 'two';
    await form.loadCapacity();
    assert.deepEqual(form.plan, selected);
    assert.equal(form.canApplySuggestion, false);
});

test('environment profiles preserve disk and can exceed old service ceilings when live capacity fits', () => {
    const named = Object.fromEntries(Object.entries(profiles()).map(([name, plan]) => [name, plan.staging]));
    const allocation = standardPlan().staging;
    allocation.disk_mb = 100;
    const form = environmentResourceAllocation(named, allocation, 'staging', '/resize', copy);
    assert.equal(form.allowanceProblem, 'checking resize');
    form.capacity = capacity();
    form.serviceOverhead = {cpu_millis: 0, memory_mb: 0};
    form.capacity.remaining = {cpu_millis: 1750, memory_mb: 1792};
    form.capacity.disk_quota_supported = true;
    form.capacity.disk_remaining_mb = 100;
    form.applyProfile(2);
    assert.equal(form.plan.staging.disk_mb, 100);
    assert.deepEqual(form.plan.staging.editor, {cpu_millis: 0, memory_mb: 0});
    assert.equal(form.allowanceProblem, 'above available capacity');
    assert.equal(form.profileAvailable(2), false);
    form.applyProfile(0);
    assert.equal(form.allowanceProblem, '');
    form.plan.staging.app.memory_mb = 513;
    assert.equal(form.allowanceProblem, '');
    assert.equal(form.profileIndex(), -1);
    form.plan.staging.app.memory_mb = 2000;
    assert.equal(form.allowanceProblem, 'above available capacity');
});

test('environment selection tracks the chosen size even when advertised allocations match', () => {
    const named = Object.fromEntries(Object.entries(profiles()).map(([name, plan]) => [name, plan.staging]));
    named.standard = structuredClone(named.lightweight);
    const form = environmentResourceAllocation(named, named.lightweight, 'staging', '/capacity', copy, false);
    form.capacity = capacity();
    assert.equal(form.environmentProfileIndex('staging'), 0);
    form.selectEnvironmentProfile(1, 'staging');
    assert.equal(form.environmentProfileIndex('staging'), 1);
    form.plan.staging.app.memory_mb += 1;
    assert.equal(form.environmentProfileIndex('staging'), -1);
    form.selectEnvironmentProfile(0, 'staging');
    assert.equal(form.environmentProfileIndex('staging'), 0);
});

test('invalid profiles and out-of-range selections surface an error without altering allocations', t => {
    t.mock.method(console, 'error', () => {});
    const form = state();
    const before = structuredClone(form.plan);
    form.applyProfile(3);
    assert.deepEqual(form.plan, before);
    assert.equal(form.profileError, 'invalid profiles');
    const invalid = profiles();
    delete invalid.lightweight.staging;
    const broken = siteResourcePlan({}, standardPlan(), false, copy, invalid);
    broken.capacity = capacity();
    assert.equal(broken.canSubmit, false);
    assert.equal(broken.profileError, 'invalid profiles');
});

test('only fitting profiles are offered and zero or one choices require no selector', () => {
    const form = state();
    assert.deepEqual(form.availableProfileIndexes(), []);
    form.capacity = capacity();
    assert.deepEqual(form.availableProfileIndexes(), [0, 1]);
    form.capacity.remaining = {cpu_millis: 13000, memory_mb: 13312};
    assert.deepEqual(form.availableProfileIndexes(), [0, 1, 2]);
    form.capacity.remaining = {cpu_millis: 475, memory_mb: 1856};
    assert.deepEqual(form.availableProfileIndexes(), [0]);
    form.capacity.remaining.memory_mb--;
    assert.deepEqual(form.availableProfileIndexes(), []);
    const named = Object.fromEntries(Object.entries(profiles()).map(([name, plan]) => [name, plan.development]));
    const environment = environmentResourceAllocation(named, named.lightweight, 'development', '/resize', copy);
    environment.capacity = capacity();
    environment.serviceOverhead = {cpu_millis: 0, memory_mb: 0};
    environment.capacity.remaining = {cpu_millis: 475, memory_mb: 1856};
    assert.deepEqual(environment.availableProfileIndexes(), [0]);
    const move = siteMigrationResources('/preview', {}, copy, standardPlan(), profiles());
    move.destinationStatus = capacity();
    move.reservationStates = {development: 'ready'};
    assert.deepEqual(move.availableProfileIndexes(), [0, 1]);
    move.destinationStatus.sites_remaining = 0;
    assert.deepEqual(move.availableProfileIndexes(), [0, 1]);
});

test('resize totals and profile availability include DNS overhead and custom SSH memory', async t => {
    const named = Object.fromEntries(Object.entries(profiles()).map(([name, plan]) => [name, plan.development]));
    named.standard.app.memory_mb = 768;
    const form = environmentResourceAllocation(named, named.standard, 'development', '/resize', copy);
    const available = {...capacity(), remaining: {cpu_millis: 2500, memory_mb: 6144}};
    t.mock.method(globalThis, 'fetch', async () => response({
        capacity: available, profiles: named, overhead: {cpu_millis: 100, memory_mb: 64},
    }));
    await form.loadCapacity();
    assert.equal(form.environmentProfileAvailable(1, 'development'), false);
    assert.equal(form.allowanceProblem, copy['resize-capacity']);
    assert.deepEqual(form.total(form.plan), {cpu_millis: 2600, memory_mb: 2880, disk_mb: 0});
    form.capacity.remaining.cpu_millis = 2600;
    assert.equal(form.environmentProfileAvailable(1, 'development'), true);
    form.plan.development.ssh.memory_mb = 1024;
    assert.equal(form.allowanceProblem, '');
    assert.equal(form.environmentProfileIndex('development'), -1);
    assert.deepEqual(form.total(form.plan), {cpu_millis: 2600, memory_mb: 3648, disk_mb: 0});
    form.capacity.remaining.memory_mb = 3647;
    assert.equal(form.allowanceProblem, copy['resize-capacity']);
    form.capacity.remaining.memory_mb = 3648;
    assert.equal(form.allowanceProblem, '');
    form.plan.development.ssh.memory_mb = '';
    assert.equal(form.allowanceProblem, copy['invalid-plan']);
});

test('resize fails closed when worker overhead is missing or invalid', async t => {
    t.mock.method(console, 'error', () => {});
    const named = Object.fromEntries(Object.entries(profiles()).map(([name, plan]) => [name, plan.development]));
    for (const overhead of [undefined, {cpu_millis: -1, memory_mb: 64}, {cpu_millis: 100}, {cpu_millis: '100', memory_mb: 64}]) {
        const form = environmentResourceAllocation(named, named.standard, 'development', '/resize', copy);
        t.mock.method(globalThis, 'fetch', async () => response({capacity: capacity(), profiles: named, overhead}));
        await form.loadCapacity();
        assert.equal(form.allowanceProblem, copy['resize-overhead-unavailable']);
        assert.equal(form.environmentProfileAvailable(1, 'development'), false);
    }
});
test('capacity verdict distinguishes enough capacity, insufficient capacity and an unverifiable worker', () => {
    const form = state();
    assert.equal(form.capacitySummary, 'select worker');
    form.loading = true;
    assert.equal(form.capacitySummary, 'checking');
    form.loading = false;
    form.capacity = capacity();
    assert.equal(form.capacitySummary, 'all three fit');
    form.capacity.remaining.memory_mb--;
    assert.equal(form.capacitySummary, 'custom limits allowed with a warning');
    form.capacity = null;
    form.error = 'Unsupported worker';
    assert.equal(form.capacitySummary, 'capacity unknown');
    assert.equal(form.canSubmit, false);
});

test('capacity follows the current worker select after form morphs and browser restoration', async t => {
    const form = state();
    let select = {value: 'one', name: 'worker_connection_id'};
    const listeners = new Map();
    let pageShow;
    form.$el = {closest: () => ({
        querySelector: selector => selector.includes('worker_connection_id') ? select : null,
        addEventListener: (name, handler) => listeners.set(name, handler),
        removeEventListener: (name, handler) => { if (listeners.get(name) === handler) listeners.delete(name); },
    })};
    t.mock.method(window, 'addEventListener', (name, handler) => { pageShow = handler; });
    t.mock.method(window, 'removeEventListener', () => {});
    t.mock.method(globalThis, 'fetch', async endpoint => {
        const available = capacity();
        available.remaining = endpoint.pathname === '/one' ? {cpu_millis: 9, memory_mb: 6} : {cpu_millis: 2000, memory_mb: 2048};
        return response({capacity: available, errors: {resources: ['Automatic recommendation does not fit.']}}, 422);
    });
    await form.init();
    assert.deepEqual(form.capacity.remaining, {cpu_millis: 9, memory_mb: 6});
    select = {value: 'two', name: 'worker_connection_id'};
    await listeners.get('change')({target: select});
    assert.deepEqual(form.capacity.remaining, {cpu_millis: 2000, memory_mb: 2048});
    // Browser history can restore a select value without dispatching change.
    select.value = 'one';
    await pageShow({persisted: true});
    assert.deepEqual(form.capacity.remaining, {cpu_millis: 9, memory_mb: 6});
    form.destroy();
    assert.equal(listeners.has('change'), false);
});

test('a reduced suggestion is not silently selected when no advertised size fits', async t => {
    const form = state();
    const suggestion = standardPlan();
    suggestion.development.app = {cpu_millis: 250, memory_mb: 256};
    const available = capacity();
    available.remaining = form.reservationTotal(suggestion);
    t.mock.method(globalThis, 'fetch', async () => response({capacity: available, suggested_plan: suggestion}));
    form.workerSelect = {value: 'one'};
    await form.loadCapacity();
    assert.equal(form.capacitySummary, 'custom limits allowed with a warning');
    assert.equal(form.canSubmit, false);
    await form.loadCapacity();
    assert.equal(form.canSubmit, false);
});

test('a smaller advertised size can be selected when standard does not fit', async t => {
    const form = state();
    form.edited = true;
    const suggestion = standardPlan();
    suggestion.development.app.memory_mb = 256;
    const available = capacity();
    available.remaining.memory_mb = form.reservationTotal(suggestion).memory_mb;
    t.mock.method(globalThis, 'fetch', async () => response({capacity: available, suggested_plan: suggestion}));
    form.workerSelect = {value: 'one'};
    await form.loadCapacity();
    assert.equal(form.canApplySuggestion, false);
    assert.equal(form.canSubmit, false);
    assert.equal(form.plan.development.app.memory_mb, 512);
    form.selectEnvironmentProfile(0, 'development');
    assert.equal(form.canSubmit, true);
});

test('custom limits cannot be submitted as an advertised size', async t => {
    const form = state();
    const available = capacity();
    available.remaining = {cpu_millis: 2000, memory_mb: 2048};
    t.mock.method(globalThis, 'fetch', async () => response({
        capacity: available, errors: {resources: ['Recommended profile does not fit.']},
    }, 422));
    form.workerSelect = {value: 'one'};
    await form.loadCapacity();
    assert.equal(form.capacitySummary, 'custom limits allowed with a warning');
    assert.equal(form.canApplySuggestion, false);
    assert.equal(form.canSubmit, false);
    for (const allocation of Object.values(form.plan)) {
        for (const [service, limits] of Object.entries(allocation)) {
            if (service !== 'disk_mb' && limits.cpu_millis > 0) {
                limits.cpu_millis = 50;
                limits.memory_mb = 128;
            }
        }
    }
    form.edited = true;
    assert.equal(form.canSubmit, false);
});

test('smaller worker sizes require an explicit choice, preserve disks and warn', async t => {
    const form = state();
    const available = capacity();
    available.remaining = {cpu_millis: 2000, memory_mb: 2048};
    available.disk_quota_supported = true;
    available.disk_remaining_mb = 100;
    const smaller = standardPlan();
    for (const [service, limits] of Object.entries(smaller.development)) {
        if (service !== 'disk_mb') {
            limits.memory_mb = 128;
            limits.cpu_millis = 50;
        }
    }
    form.plan.development.disk_mb = 100;
    t.mock.method(globalThis, 'fetch', async () => response({
        capacity: available, profiles: {lightweight: smaller, standard: smaller, expanded: smaller},
        errors: {resources: ['Recommended size does not fit.']},
    }, 422));
    form.workerSelect = {value: 'one'};
    await form.loadCapacity();
    assert.equal(form.canSubmit, false);
    assert.equal(form.profileOptionsVisible(), true);
    form.applyProfile(0);
    assert.equal(form.canSubmit, true);
    assert.equal(form.plan.development.disk_mb, 100);
    assert.equal(form.belowRecommended(), true);
    form.capacity.sites_remaining = 0;
    assert.equal(form.canSubmit, true);
});

test('worker-defined sizes below recommendation are not silently applied', async t => {
    const form = state();
    const sizes = profiles();
    sizes.standard.development.app.memory_mb = 128;
    const original = structuredClone(form.plan);
    t.mock.method(globalThis, 'fetch', async () => response({
        capacity: capacity(), suggested_plan: original, profiles: sizes,
    }));
    form.workerSelect = {value: 'one'};
    await form.loadCapacity();
    assert.deepEqual(form.plan, original);
    assert.equal(form.belowRecommended(), false);
    form.applyProfile(1);
    assert.equal(form.belowRecommended(), true);
});

test('fixed size selection preserves disk and cannot bypass capacity', () => {
    const sizes = profiles();
    const named = Object.fromEntries(Object.entries(sizes).map(([name, plan]) => [name, plan.staging]));
    const form = environmentResourceAllocation(named, named.standard, 'staging', '/capacity', copy, false);
    form.capacity = capacity();
    form.capacity.disk_quota_supported = true;
    form.capacity.disk_remaining_mb = 100;
    form.plan.staging.disk_mb = 100;
    assert.equal(form.environmentProfileAvailable(1, 'staging'), true);
    assert.equal(form.environmentProfileAvailable(0, 'staging'), true);
    form.selectEnvironmentProfile(0, 'staging');
    assert.equal(form.plan.staging.disk_mb, 100);
    assert.equal(form.environmentProfileIndex('staging'), 0);
    form.capacity.remaining.memory_mb = 1087;
    assert.equal(form.environmentProfileAvailable(0, 'staging'), false);
    assert.equal(form.allowanceProblem, 'above available capacity');
});

test('a worker that has not opted into sizes cannot enable creation', async t => {
    const form = state();
    t.mock.method(globalThis, 'fetch', async () => response({capacity: capacity(), suggested_plan: standardPlan(), profiles: {}}));
    form.workerSelect = {value: 'one'};
    await form.loadCapacity();
    assert.deepEqual(form.sizeProfiles, {});
    assert.equal(form.canSubmit, false);
    assert.equal(form.environmentProfileAvailable(0, 'development'), false);
});

test('hard worker restrictions cannot be bypassed by applying a suggestion or reducing limits', () => {
    const form = state();
    form.capacity = capacity();
    form.suggestion = standardPlan();
    form.capacity.configured = false;
    assert.equal(form.capacitySummary, 'no budget');
    assert.equal(form.canApplySuggestion, false);
    form.capacity.configured = true;
    for (const remaining of [{cpu_millis: 59, memory_mb: 10000}, {cpu_millis: 10000, memory_mb: 95}]) {
        form.capacity.remaining = remaining;
        assert.equal(form.capacitySummary, 'below allowed minimum');
        assert.equal(form.canApplySuggestion, false);
        assert.equal(form.canSubmit, false);
    }
    form.capacity.remaining = {cpu_millis: 60, memory_mb: 96};
    for (const allocation of Object.values(form.plan)) {
        for (const [service, limits] of Object.entries(allocation)) {
            if (service !== 'disk_mb' && limits.cpu_millis > 0) {
                limits.cpu_millis = 10;
                limits.memory_mb = 16;
            }
        }
    }
    assert.equal(form.canSubmit, false);
});

test('complete totals and input ceilings account for every future environment', () => {
    const form = state();
    form.capacity = capacity();
    assert.equal(form.canSubmit, true);
    form.capacity.remaining.memory_mb--;
    assert.equal(form.problem, 'over capacity');
    assert.equal(form.maximum('development', 'app', 'memory_mb'), 511);
    form.plan.development.app.memory_mb--;
    assert.equal(form.canSubmit, false);
    form.plan.production.app.cpu_millis = 10.5;
    assert.equal(form.problem, 'invalid plan');
    assert.equal(form.canSubmit, false);
});

test('environment quota limits block submission', () => {
    const form = state();
    form.capacity = capacity();
    for (const allocation of Object.values(form.plan)) allocation.disk_mb = 100;
    assert.equal(form.problem, 'no quotas');
    form.capacity.disk_quota_supported = true;
    form.capacity.disk_remaining_mb = 99;
    assert.equal(form.canSubmit, false);
    form.capacity.disk_remaining_mb = 100;
    assert.equal(form.canSubmit, true);
    form.plan.staging.disk_mb++;
    assert.equal(form.canSubmit, true);
});

test('late responses cannot replace the selected worker capacity', async t => {
    const pending = [];
    t.mock.method(globalThis, 'fetch', () => new Promise(resolve => pending.push(resolve)));
    const form = state();
    form.workerSelect = {value: 'one'};
    const first = form.loadCapacity();
    assert.equal(form.canSubmit, false);
    form.workerSelect.value = 'two';
    const second = form.loadCapacity();
    const latest = capacity();
    latest.remaining = {cpu_millis: 0, memory_mb: 0};
    pending[1](response({capacity: latest, suggested_plan: standardPlan()}));
    await second;
    pending[0](response({capacity: capacity(), suggested_plan: standardPlan()}));
    await first;
    assert.equal(form.capacity.remaining.cpu_millis, 0);
    assert.equal(form.canSubmit, false);
});

test('capacity refresh preserves edits made before the response arrives', async t => {
    let finish;
    t.mock.method(globalThis, 'fetch', () => new Promise(resolve => { finish = resolve; }));
    const form = state();
    form.workerSelect = {value: 'one'};
    const request = form.loadCapacity();
    form.plan.development.app.memory_mb = 400;
    form.edited = true;
    finish(response({capacity: capacity(), suggested_plan: standardPlan()}));
    await request;
    assert.equal(form.plan.development.app.memory_mb, 400);
    assert.equal(form.canSubmit, false);
    form.selectEnvironmentProfile(0, 'development');
    assert.deepEqual(form.plan.development, profiles().lightweight.development);
});

test('invalid worker suggestions fail explicitly instead of enabling creation', async t => {
    t.mock.method(console, 'error', () => {});
    t.mock.method(globalThis, 'fetch', async () => response({capacity: capacity(), suggested_plan: {}}));
    const form = state();
    form.workerSelect = {value: 'one'};
    await form.loadCapacity();
    assert.equal(form.error, 'invalid response');
    assert.equal(form.capacity, null);
    assert.equal(form.canSubmit, false);
});

test('destination resource reductions require fresh explicit approval', async t => {
    window.location = {href: 'http://localhost/site'};
    t.mock.method(globalThis, 'fetch', async () => response({
        status: capacity(), reservation_states: {development: 'ready'}, reserve_all_environments: false,
        profiles: profiles(),
        resource_plan: standardPlan(), source_plan: standardPlan(), resources_changed: true,
        resource_fingerprint: 'a'.repeat(64),
    }));
    const form = siteMigrationResources('/preview', {}, copy, standardPlan(), profiles());
    form.destination = 'one';
    await form.loadResources();
    assert.equal(form.resourcesReady, false);
    form.resourcesApproved = true;
    assert.equal(form.resourcesReady, true);
    const refresh = form.loadResources();
    assert.equal(form.resourcesReady, false);
    assert.equal(form.resourcesApproved, false);
    await refresh;
    assert.equal(form.resourcesReady, false);
});

test('fit-to-worker requests opt in to lower allowances and still require approval', async t => {
    window.location = {href: 'http://localhost/site'};
    let requested;
    t.mock.method(globalThis, 'fetch', async url => {
        requested = url.searchParams.get('fit');
        return response({
            status: capacity(), reservation_states: {development: 'ready'}, reserve_all_environments: false,
            profiles: profiles(),
            resource_plan: profiles().lightweight, source_plan: standardPlan(), resources_changed: true,
            resource_fingerprint: 'b'.repeat(64),
        });
    });
    const form = siteMigrationResources('/preview', {}, copy, standardPlan(), profiles());
    form.destination = 'two';
    await form.allocateToFit();
    assert.equal(requested, '1');
    assert.equal(form.sizingMode, 'fit');
    assert.equal(form.resourcesReady, false);
    form.resourcesApproved = true;
    assert.equal(form.resourcesReady, true);
    form.invalidateResources();
    assert.equal(form.resources, null);
    assert.equal(form.resourcesApproved, false);
});

test('late fitted destination previews cannot unlock a different destination', async t => {
    window.location = {href: 'http://localhost/site'};
    let finish;
    t.mock.method(globalThis, 'fetch', () => new Promise(resolve => { finish = resolve; }));
    const form = siteMigrationResources('/preview', {}, copy, standardPlan(), profiles());
    form.destination = 'one';
    const pending = form.allocateToFit();
    form.destination = 'two';
    form.invalidateResources();
    finish(response({
        status: capacity(), reservation_states: {development: 'ready'}, reserve_all_environments: false,
        resource_plan: form.editablePlan, source_plan: standardPlan(), resources_changed: true,
        resource_fingerprint: 'b'.repeat(64),
    }));
    await pending;
    assert.equal(form.resources, null);
    assert.equal(form.resourcesReady, false);
});

test('destination profile buttons preserve disk and require a new review and approval', async t => {
    window.location = {href: 'http://localhost/site'};
    t.mock.method(globalThis, 'fetch', async url => response({
        status: capacity(), reservation_states: {development: 'ready'}, reserve_all_environments: false,
        profiles: profiles(),
        resource_plan: JSON.parse(url.searchParams.get('resource_plan')), source_plan: standardPlan(),
        resources_changed: true, resource_fingerprint: 'c'.repeat(64),
    }));
    const initial = standardPlan();
    initial.development.disk_mb = 123;
    const form = siteMigrationResources('/preview', {}, copy, initial, profiles());
    form.destination = 'two';
    const firstReview = form.applyProfile(0);
    assert.equal(form.profileIndex(), 0);
    assert.equal(form.sizingMode, 'profile');
    assert.equal(form.editablePlan.development.disk_mb, 123);
    assert.equal(form.resourcesReady, false);
    await firstReview;
    form.resourcesApproved = true;
    assert.equal(form.resourcesReady, true);
    const secondReview = form.applyProfile(1);
    assert.equal(form.resources, null);
    assert.equal(form.resourcesApproved, false);
    assert.equal(form.resourcesReady, false);
    await secondReview;
});

test('stopped environments remain included in destination reservation estimates', () => {
    const form = siteMigrationResources('/preview', {}, copy, standardPlan(), profiles());
    form.destinationStatus = {...capacity(), remaining: {cpu_millis: 5000, memory_mb: 10000},
        disk_quota_supported: true, disk_remaining_mb: 0};
    form.reservationStates = {development: 'stopped', production: 'ready'};

    assert.equal(form.profileAvailable(1), false);
});

test('production-only migrations keep profiles and submitted plans within the entitlement', async t => {
    const initial = {production: standardPlan().production};
    const scoped = Object.fromEntries(Object.entries(profiles()).map(([name, plan]) => [name, {production: plan.production}]));
    let submitted;
    t.mock.method(globalThis, 'fetch', async url => {
        submitted = JSON.parse(url.searchParams.get('resource_plan'));
        return response({
            status: capacity(), reservation_states: {production: 'ready'}, profiles: scoped,
            resource_plan: submitted, source_plan: initial, resources_changed: true,
            resource_fingerprint: 'c'.repeat(64),
        });
    });
    const form = siteMigrationResources('/preview', {}, copy, initial, profiles());
    form.destination = 'two';
    await form.applyProfile(0);
    assert.deepEqual(Object.keys(submitted), ['production']);
    assert.equal(form.resourceError, '');
    form.resourcesApproved = true;
    assert.equal(form.resourcesReady, true);
});
