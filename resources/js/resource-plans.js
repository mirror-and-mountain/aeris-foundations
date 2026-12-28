import {environmentCapacity, applicationRuntimeLimit} from './environment-capacity.js';

const minimumServiceLimits = {cpu_millis: 10, memory_mb: 16};

const validResourceCapacity = capacity => !!capacity && capacity.environment_reservations === true
    && typeof capacity.configured === 'boolean' && typeof capacity.disk_quota_supported === 'boolean'
    && (!('environments_registered' in capacity)
        || (Number.isInteger(capacity.environments_registered) && capacity.environments_registered >= 0))
    && Number.isInteger(capacity.disk_remaining_mb) && ['budget', 'remaining'].every(field =>
        ['cpu_millis', 'memory_mb'].every(unit => Number.isInteger(capacity[field]?.[unit])));

const validResourceAllocation = (allocation, name) => {
    const services = ['app', 'database', 'setup', 'ssh', 'editor', 'test_db'];
    return ['development', 'staging', 'production'].includes(name)
        && !!allocation && typeof allocation === 'object' && Object.keys(allocation).length === services.length + 1
            && Number.isInteger(allocation.disk_mb) && allocation.disk_mb >= 0 && allocation.disk_mb <= 1048576
            && services.every(service => {
                const limits = allocation[service];
                const unused = name !== 'development' && ['editor', 'test_db'].includes(service);
                return !!limits && Object.keys(limits).length === 2
                    && ['cpu_millis', 'memory_mb'].every(unit => Number.isInteger(limits[unit]) && (unused ? limits[unit] === 0
                        : limits[unit] >= minimumServiceLimits[unit]
                            && limits[unit] <= (unit === 'cpu_millis' ? 1000000 : 1048576)));
            });
};

const validResourcePlan = plan => !!plan && typeof plan === 'object' && !Array.isArray(plan)
    && Object.keys(plan).length > 0 && Object.keys(plan).every(name => validResourceAllocation(plan[name], name));

const matchesProfile = (plan, profile) => !!plan && Object.entries(profile).every(([name, allocation]) =>
    Object.entries(allocation).every(([service, limits]) => service === 'disk_mb'
        || ['cpu_millis', 'memory_mb'].every(unit => Number(plan[name]?.[service]?.[unit]) === limits[unit])));

const resourceTotals = plan => {
    const total = {cpu_millis: 0, memory_mb: 0, disk_mb: 0};
    for (const allocation of Object.values(plan)) {
        total.disk_mb += Number(allocation.disk_mb);
        for (const [service, limits] of Object.entries(allocation)) {
            if (service !== 'disk_mb') {
                total.cpu_millis += Number(limits.cpu_millis);
                total.memory_mb += Number(limits.memory_mb);
            }
        }
    }
    return total;
};

const validReservationStates = states => !!states && typeof states === 'object'
    && Object.keys(states).length > 0 && Object.keys(states).length <= 3
    && Object.entries(states).every(([name, state]) => ['development', 'staging', 'production'].includes(name)
        && ['ready', 'stopped'].includes(state));

const reservationTotals = (plan, states, restoreStopped) => {
    const total = {cpu_millis: 0, memory_mb: 0, disk_mb: 0};
    const temporary = {cpu_millis: 0, memory_mb: 0};
    for (const [name, state] of Object.entries(states)) {
        const cost = resourceTotals({[name]: plan[name]});
        total.disk_mb += cost.disk_mb;
        for (const unit of ['cpu_millis', 'memory_mb']) {
            total[unit] += cost[unit];
            if (restoreStopped && ['stopped', 'removed'].includes(state)) {
                temporary[unit] = Math.max(temporary[unit], cost[unit]);
            }
        }
    }
    for (const unit of Object.keys(temporary)) total[unit] += temporary[unit];
    return total;
};

export const environmentSizeCatalog = (sizes, workers, copy, allocationDefaults = {}) => ({
    sizes,
    workers,
    copy,
    allocationDefaults,
    referenceWorker: '',
    nextId: 0,
    configuring: null,
    init() {
        for (const [environment, rows] of Object.entries(this.sizes)) {
            for (const size of rows) this.prepare(size, environment);
        }
    },
    prepare(size, environment) {
        size.allocation = {...JSON.parse(JSON.stringify(this.allocationDefaults[environment] ?? {})), ...size.allocation};
        delete size.custom_allocation;
        this.updateTotals(size, environment);
    },
    add(environment) {
        const size = {id: 'new-' + Date.now() + '-' + this.nextId++, name: '', cpu_millis: 0, memory_mb: 0, disk_mb: 0};
        this.prepare(size, environment);
        this.sizes[environment].push(size);
    },
    services(environment) {
        return environment === 'development'
            ? ['app', 'database', 'setup', 'ssh', 'editor', 'test_db']
            : ['app', 'database', 'setup', 'ssh'];
    },
    updateTotals(size, environment) {
        Object.assign(size, this.allocationTotals(size.allocation, environment));
    },
    allocationTotals(allocation, environment) {
        const total = field => this.services(environment).reduce((sum, service) => sum + Number(allocation[service]?.[field] || 0), 0);
        return {cpu_millis: total('cpu_millis'), memory_mb: total('memory_mb')};
    },
    configure(size, environment) {
        this.configuring = {size, environment, allocation: Object.fromEntries(this.services(environment)
            .map(service => [service, {...size.allocation[service]}]))};
    },
    get configuringTotals() {
        return this.configuring ? this.allocationTotals(this.configuring.allocation, this.configuring.environment) : {cpu_millis: 0, memory_mb: 0};
    },
    get configuringApplicationRuntime() {
        return this.configuring ? applicationRuntimeLimit(this.configuring.allocation) : null;
    },
    get configuringValid() {
        return !!this.configuring && Object.values(this.configuring.allocation).every(limits =>
            [['cpu_millis', 10, 1000000], ['memory_mb', 16, 1048576]].every(([unit, minimum, maximum]) =>
                Number.isInteger(limits[unit]) && limits[unit] >= minimum && limits[unit] <= maximum));
    },
    saveConfiguration() {
        if (!this.configuringValid) return false;
        const {size, environment, allocation} = this.configuring;
        for (const [service, limits] of Object.entries(allocation)) size.allocation[service] = {...limits};
        this.updateTotals(size, environment);
        this.configuring = null;
        return true;
    },
    estimate(size, environment) {
        const capacity = this.workers[this.referenceWorker];
        if (!this.referenceWorker) return this.copy['select-worker'];
        if (!capacity?.configured || !capacity.budget) return this.copy.unverified;
        const cpu = Number(size.cpu_millis), memory = Number(size.memory_mb), disk = Number(size.disk_mb);
        if (!Number.isInteger(cpu) || cpu <= 0 || !Number.isInteger(memory) || memory <= 0 || !Number.isInteger(disk) || disk < 0) return '—';
        if (disk > 0 && !capacity.disk_quota_supported) return this.copy['quota-unavailable'];
        const overhead = capacity.new_environment_overhead;
        if (!['cpu_millis', 'memory_mb'].every(unit => Number.isInteger(overhead?.[unit]) && overhead[unit] >= 0)) {
            return this.copy['overhead-unknown'];
        }
        const cost = environmentCapacity({cpu_millis: cpu, memory_mb: memory}, overhead);
        const totalLimit = capacity.environment_limit_supported && capacity.max_environments > 0 ? capacity.max_environments : Infinity;
        const typeLimit = capacity.environment_type_limits_supported && capacity.environment_type_limits?.[environment] > 0
            ? capacity.environment_type_limits[environment] : Infinity;
        return Math.min(Math.floor(capacity.budget.cpu_millis / cost.cpu_millis),
            Math.floor(capacity.budget.memory_mb / cost.memory_mb),
            disk > 0 ? Math.floor(capacity.disk_budget_mb / disk) : Infinity, totalLimit, typeLimit);
    },
});

export const portalSizePicker = (catalog, initialPlan, endpoints, environmentMode, copy) => ({
    catalog,
    endpoints,
    environmentMode,
    plan: JSON.parse(JSON.stringify(initialPlan)),
    selected: '',
    capacity: null,
    loading: false,
    error: '',
    request: 0,
    form: null,
    listener: null,
    selectedWorkerId: '',
    selectedEnvironmentName: 'development',
    init() {
        this.form = this.$el.closest('form');
        this.refreshSelection();
        this.listener = event => {
            if (event.target.matches('[name="environment"], [name="name"], [name="worker_connection_id"], [data-resource-worker]')) {
                if (event.target.matches('[name="environment"], [name="name"]')) this.selected = '';
                return this.loadCapacity();
            }
        };
        this.form.addEventListener('change', this.listener);
    },
    destroy() {
        this.request++;
        this.form.removeEventListener('change', this.listener);
    },
    refreshSelection() {
        this.selectedEnvironmentName = this.form?.querySelector(this.environmentMode ? '[name="name"]' : '[name="environment"]')?.value || 'development';
        this.selectedWorkerId = this.form?.querySelector('[data-resource-worker], [name="worker_connection_id"]')?.value || '';
    },
    environmentName() {
        return this.selectedEnvironmentName;
    },
    workerId() {
        return this.selectedWorkerId;
    },
    get currentSize() {
        return this.catalog[this.environmentName()]?.find(size => size.id === this.selected);
    },
    choose() {
        if (this.currentSize) this.plan[this.environmentName()] = JSON.parse(JSON.stringify(this.currentSize.allocation));
        this.loadCapacity();
    },
    get problem() {
        if (!this.selected || !this.currentSize) return copy['choose-size'];
        if (!this.workerId()) return copy['select-worker'];
        if (this.loading) return copy.checking;
        if (this.error) return this.error;
        if (!this.capacity) return copy['capacity-unknown'];
        if (!this.capacity.configured) return copy.unconfigured;
        const allocation = this.currentSize.allocation;
        const total = resourceTotals({allocation});
        if (total.disk_mb > 0 && !this.capacity.disk_quota_supported) return copy['quota-unavailable'];
        if (total.cpu_millis > this.capacity.remaining.cpu_millis || total.memory_mb > this.capacity.remaining.memory_mb
            || total.disk_mb > this.capacity.disk_remaining_mb) return copy['over-capacity'];
        return '';
    },
    get ready() {
        return !this.problem && !!this.capacity && this.currentSize != null;
    },
    async loadCapacity() {
        this.refreshSelection();
        const request = ++this.request;
        this.capacity = null;
        this.error = '';
        this.loading = false;
        const worker = this.workerId();
        const environment = this.environmentName();
        if (!this.currentSize || !worker) return;
        const endpoint = this.environmentMode ? this.endpoints : this.endpoints[worker];
        if (!endpoint) {
            this.error = copy.failed;
            return;
        }
        this.loading = true;
        try {
            const url = new URL(endpoint, window.location.href);
            url.searchParams.set(this.environmentMode ? 'name' : 'environment', environment);
            if (this.environmentMode) url.searchParams.set('worker_connection_id', worker);
            const response = await fetch(url, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) throw new Error(copy.failed);
            const body = await response.json();
            if (request !== this.request) return;
            if (!body.capacity) throw new Error(Object.values(body.errors || {}).flat().join(' ') || body.message || copy.failed);
            if (!validResourceCapacity(body.capacity)) throw new Error(copy['invalid-response']);
            this.capacity = body.capacity;
        } catch (error) {
            console.error('Loading worker capacity failed.', error);
            if (request === this.request) this.error = error.message || copy.failed;
        } finally {
            if (request === this.request) this.loading = false;
        }
    },
});

const resourceProfiles = (profiles, initialPlan, copy, planField = 'plan') => {
    const names = ['lightweight', 'standard', 'expanded'];
    const validProfiles = values => values && typeof values === 'object'
        && Object.keys(values).every(name => names.includes(name)
            && values[name] && Object.keys(values[name]).length === Object.keys(initialPlan).length
            && Object.keys(initialPlan).every(environment => validResourceAllocation(values[name][environment], environment)));
    const valid = validProfiles(profiles);
    if (!valid) console.error('Invalid resource profiles.');
    return {
        [planField]: JSON.parse(JSON.stringify(initialPlan)),
        sizeProfiles: profiles,
        selectedEnvironmentProfiles: {},
        profileError: valid ? '' : copy.invalid,
        setSizeProfiles(values) {
            if (!validProfiles(values)) throw new Error(copy.invalid);
            this.sizeProfiles = values;
        },
        profileScope(plan) {
            return plan;
        },
        total(plan) {
            return resourceTotals(plan);
        },
        profileIndex() {
            return valid ? names.findIndex(name => this.sizeProfiles[name] && matchesProfile(this[planField], this.sizeProfiles[name])) : -1;
        },
        profileLabel() {
            return this.profileIndex() < 0 ? copy.custom : copy[names[this.profileIndex()]].label;
        },
        profileDescription() {
            return this.profileIndex() < 0 ? copy['custom-help'] : copy[names[this.profileIndex()]].description;
        },
        applyProfile(index) {
            if (!valid || !this[planField] || !Number.isInteger(index) || index < 0 || index >= names.length || !this.sizeProfiles[names[index]]) {
                console.error('Invalid resource profile selection.', index);
                this.profileError = copy.invalid;
                return;
            }
            const next = JSON.parse(JSON.stringify(this.sizeProfiles[names[index]]));
            for (const name of Object.keys(next)) next[name].disk_mb = this[planField][name].disk_mb;
            this[planField] = next;
            this.edited = true;
        },
        environmentProfileIndex(environment) {
            const matches = name => this.sizeProfiles[name]?.[environment]
                && matchesProfile({[environment]: this[planField][environment]}, {[environment]: this.sizeProfiles[name][environment]});
            const selected = this.selectedEnvironmentProfiles[environment];
            return Number.isInteger(selected) && matches(names[selected]) ? selected : names.findIndex(matches);
        },
        environmentProfileTotal(index, environment) {
            return this.total({[environment]: this.sizeProfiles[names[index]][environment]});
        },
        selectEnvironmentProfile(index, environment) {
            const profile = this.sizeProfiles[names[index]]?.[environment];
            if (!profile || !this.environmentProfileAvailable(index, environment)) return;
            this[planField][environment] = {...JSON.parse(JSON.stringify(profile)), disk_mb: this[planField][environment].disk_mb};
            this.selectedEnvironmentProfiles[environment] = index;
            this.edited = true;
        },
        availableProfileIndexes() {
            const indexes = [];
            for (const [index, name] of names.entries()) {
                if (!this.profileAvailable(index)) continue;
                const duplicate = indexes.findIndex(previous =>
                    matchesProfile(this.profileScope(this.sizeProfiles[name]), this.profileScope(this.sizeProfiles[names[previous]])));
                if (duplicate < 0) indexes.push(index);
                else if (index === this.profileIndex()) indexes[duplicate] = index;
            }
            return indexes;
        },
        profileOptionsVisible() {
            const indexes = this.availableProfileIndexes();
            return indexes.length > 1 || (indexes.length === 1 && this.profileIndex() !== indexes[0]);
        },
        belowRecommended() {
            const current = this.profileScope(this[planField]);
            const recommended = this.profileScope(profiles.lightweight);
            return !!current && Object.entries(current).some(([environment, allocation]) =>
                Object.entries(allocation).some(([service, limits]) => service !== 'disk_mb'
                    && ['cpu_millis', 'memory_mb'].some(unit => limits[unit] < recommended[environment][service][unit])));
        },
        profileAvailable() {
            return false;
        },
        profilesChecked() {
            return false;
        },
    };
};

export const siteResourcePlan = (endpoints, initialPlan, restored, copy, profiles) => ({
    ...resourceProfiles(profiles, initialPlan, copy.profiles),
    capacity: null,
    suggestion: null,
    edited: restored,
    loading: false,
    error: '',
    suggestionError: '',
    request: 0,
    workerSelect: null,
    workerForm: null,
    workerListener: null,
    pageShowListener: null,
    capacityWorker: '',
    init() {
        this.workerForm = this.$el.closest('form');
        this.workerSelect = this.workerForm.querySelector('[name="worker_connection_id"]');
        this.workerListener = event => {
            if (['worker_connection_id', 'environment'].includes(event.target.name)) return this.loadCapacity();
        };
        this.pageShowListener = event => {
            if (event.persisted || this.workerValue() !== this.capacityWorker) return this.loadCapacity();
        };
        this.workerForm.addEventListener('change', this.workerListener);
        window.addEventListener('pageshow', this.pageShowListener);
        return this.loadCapacity();
    },
    destroy() {
        this.request++;
        this.workerForm.removeEventListener('change', this.workerListener);
        window.removeEventListener('pageshow', this.pageShowListener);
    },
    workerValue() {
        return (this.workerForm ? this.workerForm.querySelector('[name="worker_connection_id"]') : this.workerSelect)?.value || '';
    },
    environmentValue() {
        return this.workerForm?.querySelector('[name="environment"]')?.value || 'development';
    },
    reservationPlan(plan = this.plan) {
        return {[this.environmentValue()]: plan[this.environmentValue()]};
    },
    profileScope(plan) {
        return this.reservationPlan(plan);
    },
    reservationTotal(plan = this.plan) {
        return resourceTotals(this.reservationPlan(plan));
    },
    total(plan = this.plan) {
        return resourceTotals(plan);
    },
    get valid() {
        return validResourcePlan(this.plan);
    },
    get problemCode() {
        if (this.loading || !this.capacity || this.error) return '';
        if (!this.capacity.configured) return 'unconfigured';
        if (!this.valid) return 'invalid-plan';
        const services = Object.values(this.reservationPlan()).flatMap(allocation => Object.entries(allocation))
            .filter(([service, limits]) => service !== 'disk_mb' && limits.cpu_millis > 0).length;
        if (this.capacity.remaining.cpu_millis < services * minimumServiceLimits.cpu_millis
            || this.capacity.remaining.memory_mb < services * minimumServiceLimits.memory_mb) return 'minimum-capacity';
        const total = this.reservationTotal();
        if (total.disk_mb > 0 && !this.capacity.disk_quota_supported) return 'quota-unavailable';
        if (total.cpu_millis > this.capacity.remaining.cpu_millis
            || total.memory_mb > this.capacity.remaining.memory_mb
            || total.disk_mb > this.capacity.disk_remaining_mb) return 'over-capacity';
        return '';
    },
    get problem() {
        return this.problemCode ? copy[this.problemCode] : '';
    },
    get canApplySuggestion() {
        if (!validResourcePlan(this.suggestion)) return false;
        const plan = JSON.parse(JSON.stringify(this.suggestion));
        for (const name of Object.keys(plan)) plan[name].disk_mb = this.plan[name].disk_mb;
        return this.planFits(plan);
    },
    planFits(plan) {
        if (!this.capacity?.configured || !validResourcePlan(plan)) return false;
        const total = this.reservationTotal(plan);
        return total.cpu_millis <= this.capacity.remaining.cpu_millis
            && total.memory_mb <= this.capacity.remaining.memory_mb
            && (total.disk_mb === 0 || this.capacity.disk_quota_supported)
            && total.disk_mb <= this.capacity.disk_remaining_mb;
    },
    get canSubmit() {
        return !!this.capacity && !this.loading && !this.error && !this.profileError && !this.problem && this.valid
            && this.environmentProfileIndex(this.environmentValue()) >= 0
            && (!this.workerForm || this.workerValue() === this.capacityWorker);
    },
    environmentProfileAvailable(index, environment) {
        const profile = this.sizeProfiles[['lightweight', 'standard', 'expanded'][index]]?.[environment];
        if (!profile || !this.capacity?.configured || this.loading || this.error || this.profileError) return false;
        const plan = JSON.parse(JSON.stringify(this.plan));
        plan[environment] = {...profile, disk_mb: plan[environment].disk_mb};
        return this.planFits(plan);
    },
    profileAvailable(index) {
        if (!this.sizeProfiles[['lightweight', 'standard', 'expanded'][index]]) return false;
        if (!this.capacity?.configured || this.loading || this.error || this.profileError) return false;
        const total = this.reservationTotal(this.sizeProfiles[['lightweight', 'standard', 'expanded'][index]]);
        const disk = this.reservationTotal().disk_mb;
        return total.cpu_millis <= this.capacity.remaining.cpu_millis && total.memory_mb <= this.capacity.remaining.memory_mb
            && (disk === 0 || this.capacity.disk_quota_supported) && disk <= this.capacity.disk_remaining_mb;
    },
    profilesChecked() {
        return !!this.capacity && !this.loading && !this.error;
    },
    get capacitySummary() {
        if (this.loading) return copy.checking;
        if (this.error) return copy['capacity-unknown'];
        if (!this.capacity) return copy['select-worker'];
        if (Object.keys(this.sizeProfiles).length === 0) return copy.profiles['no-advertised'];
        if (this.environmentProfileIndex(this.environmentValue()) < 0) return copy['choose-size'];
        if (this.problemCode === 'over-capacity') {
            return this.canApplySuggestion ? copy['capacity-adjustable'] : copy['capacity-manual'];
        }
        if (this.problem) return this.problem;
        if (this.suggestionError && !this.suggestion) return copy['capacity-custom'];
        const original = this.reservationTotal(initialPlan);
        const selected = this.reservationTotal();
        if (!this.edited && this.canApplySuggestion
            && (selected.cpu_millis < original.cpu_millis || selected.memory_mb < original.memory_mb)) {
            return copy['capacity-adjusted'];
        }
        return copy['capacity-fits'];
    },
    maximum(name, service, unit) {
        const bound = unit === 'cpu_millis' ? 1000000 : 1048576;
        if (!this.capacity) return bound;
        if (name !== this.environmentValue()) return bound;
        return Math.max(minimumServiceLimits[unit], Math.min(bound,
            this.capacity.remaining[unit] - this.reservationTotal()[unit] + Number(this.plan[name][service][unit])));
    },
    diskMaximum(name) {
        if (!this.capacity?.disk_quota_supported) return 0;
        if (name !== this.environmentValue()) return 1048576;
        return Math.max(0, Math.min(1048576,
            this.capacity.disk_remaining_mb - this.reservationTotal().disk_mb + Number(this.plan[name].disk_mb)));
    },
    applySuggestion() {
        if (!this.canApplySuggestion) return;
        const plan = JSON.parse(JSON.stringify(this.suggestion));
        for (const name of Object.keys(plan)) plan[name].disk_mb = this.plan[name].disk_mb;
        this.plan = plan;
        this.edited = false;
    },
    async loadCapacity() {
        const request = ++this.request;
        const worker = this.workerValue();
        const environment = this.environmentValue();
        this.capacityWorker = worker;
        this.capacity = null;
        this.suggestion = null;
        this.error = '';
        this.suggestionError = '';
        this.loading = false;
        const endpoint = endpoints[worker];
        if (!endpoint) return;
        this.loading = true;
        try {
            const url = new URL(endpoint, window.location.href);
            url.searchParams.set('environment', environment);
            const response = await fetch(url, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error(copy.failed);
            }
            const body = await response.json();
            if (request !== this.request) return;
            if (worker !== this.workerValue() || environment !== this.environmentValue()) {
                this.loadCapacity();
                return;
            }
            if (!response.ok && response.status !== 422) throw new Error(copy.failed);
            if (!body.capacity) {
                throw new Error(Object.values(body.errors || {}).flat().join(' ') || copy.failed);
            }
            const capacity = body.capacity;
            if (!validResourceCapacity(capacity)) {
                throw new Error(copy['invalid-response']);
            }
            if ((response.ok || body.suggested_plan != null) && !validResourcePlan(body.suggested_plan)) {
                throw new Error(copy['invalid-response']);
            }
            this.setSizeProfiles(body.profiles);
            this.capacity = capacity;
            this.suggestion = null;
            this.suggestionError = Object.values(body.errors || {}).flat().join(' ');
        } catch (error) {
            console.error('Loading worker capacity failed.', error);
            if (request === this.request) {
                this.capacity = null;
                this.error = error.message || copy.failed;
            }
        } finally {
            if (request === this.request) this.loading = false;
        }
    },
});

export const environmentResourceAllocation = (profiles, allocation, environment, endpoint, copy, existing = true, sizes = [], selectedSize = '') => ({
    ...resourceProfiles(Object.fromEntries(Object.entries(profiles).map(([name, limits]) => [name, {[environment]: limits}])),
        {[environment]: allocation}, copy.profiles),
    edited: false,
    capacity: null,
    serviceOverhead: existing ? null : {cpu_millis: 0, memory_mb: 0},
    loading: false,
    error: '',
    request: 0,
    sizes,
    selectedSize,
    selectHostingSize() {
        const selected = this.sizes.find(size => size.id === this.selectedSize);
        if (selected) this.plan[environment] = JSON.parse(JSON.stringify(selected.allocation));
    },
    get selectedSizeMatches() {
        if (!this.selectedSize) return true;
        const size = this.sizes.find(option => option.id === this.selectedSize);
        if (!size) return false;
        return Object.entries(size.allocation).every(([service, limits]) => service === 'disk_mb'
            ? this.plan[environment].disk_mb === limits
            : this.plan[environment][service]?.cpu_millis === limits.cpu_millis
                && this.plan[environment][service]?.memory_mb === limits.memory_mb);
    },
    init() {
        return this.loadCapacity();
    },
    destroy() {
        this.request++;
    },
    get allowanceProblem() {
        if (this.error) return this.error;
        if (!this.capacity || this.loading) return copy['resize-checking'];
        if (!validResourceAllocation(this.plan[environment], environment)) return copy['invalid-plan'];
        if (!this.selectedSizeMatches) return copy['resize-size-mismatch'];
        if (!existing && this.environmentProfileIndex(environment) < 0) return copy['choose-size'];
        if (existing && this.plan[environment].disk_mb !== allocation.disk_mb
            && (this.plan[environment].disk_mb === 0 || allocation.disk_mb === 0)) return copy['disk-change'];
        return this.allocationFits(this.plan[environment]) ? '' : copy['resize-capacity'];
    },
    allocationFits(limits) {
        if (!this.capacity?.configured || !this.serviceOverhead || this.loading || this.error || this.profileError) return false;
        const total = this.total({[environment]: limits});
        return total.cpu_millis <= this.capacity.remaining.cpu_millis && total.memory_mb <= this.capacity.remaining.memory_mb
            && (total.disk_mb === 0 || this.capacity.disk_quota_supported) && total.disk_mb <= this.capacity.disk_remaining_mb;
    },
    total(plan) {
        const total = resourceTotals(plan);
        for (const unit of ['cpu_millis', 'memory_mb']) total[unit] += this.serviceOverhead?.[unit] ?? 0;
        return total;
    },
    applicationRuntime(limits) {
        return applicationRuntimeLimit(limits);
    },
    environmentProfileAvailable(index, name) {
        if (name !== environment) return false;
        const profile = this.sizeProfiles[['lightweight', 'standard', 'expanded'][index]]?.[environment];
        return !!profile && this.allocationFits({...profile, disk_mb: this.plan[environment].disk_mb});
    },
    profileAvailable(index) {
        const profile = this.sizeProfiles[['lightweight', 'standard', 'expanded'][index]]?.[environment];
        if (!profile) return false;
        const next = {...profile, disk_mb: this.plan[environment].disk_mb};
        return this.allocationFits(next);
    },
    profilesChecked() {
        return !!this.capacity && !this.loading && !this.error;
    },
    async loadCapacity() {
        const request = ++this.request;
        this.capacity = null;
        this.error = '';
        this.loading = true;
        try {
            const response = await fetch(endpoint, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) throw new Error(copy.failed);
            const body = await response.json();
            if (request !== this.request) return;
            if (!response.ok) throw new Error(Object.values(body.errors || {}).flat().join(' ') || body.message || copy.failed);
            if (!validResourceCapacity(body.capacity)) throw new Error(copy['invalid-response']);
            if (existing && (!body.overhead || Object.keys(body.overhead).length !== 2
                || !Object.entries({cpu_millis: 1000000, memory_mb: 1048576}).every(([unit, maximum]) =>
                    Number.isInteger(body.overhead[unit]) && body.overhead[unit] >= 0 && body.overhead[unit] <= maximum))) {
                throw new Error(copy['resize-overhead-unavailable']);
            }
            this.setSizeProfiles(Object.fromEntries(Object.entries(body.profiles).map(([name, limits]) => [name, {[environment]: limits}])));
            if (existing) this.serviceOverhead = body.overhead;
            this.capacity = body.capacity;
        } catch (error) {
            console.error('Loading environment resize capacity failed.', error);
            if (request === this.request) this.error = error.message || copy.failed;
        } finally {
            if (request === this.request) this.loading = false;
        }
    },
});

export const siteMigrationResources = (endpoint, plans, copy, initialPlan, profiles) => {
    const names = Object.keys(initialPlan ?? profiles.standard);
    const scopedProfiles = Object.fromEntries(Object.entries(profiles).map(([name, plan]) =>
        [name, Object.fromEntries(names.filter(environment => environment in plan).map(environment => [environment, plan[environment]]))]));
    const controls = resourceProfiles(scopedProfiles, initialPlan ?? scopedProfiles.standard, copy.profiles, 'editablePlan');
    return {
        ...controls,
        busy: false,
        destination: '',
        plans,
        resources: null,
        resourcesApproved: false,
        resourceLoading: false,
        resourceError: '',
        destinationStatus: null,
        reservationStates: null,
        sizingMode: 'recommended',
        editablePlan: validResourcePlan(initialPlan) ? JSON.parse(JSON.stringify(initialPlan)) : null,
        request: 0,
        get resourcesReady() {
            return !!this.resources && !this.resourceLoading && !this.resourceError && !this.profileError
                && (this.sizingMode !== 'profile' || JSON.stringify(this.editablePlan) === JSON.stringify(this.resources.resource_plan))
                && (!this.resources.resources_changed || this.resourcesApproved);
        },
        profileLabel() {
            return this.resources && this.profileIndex() < 0 ? copy.profiles.adjusted : controls.profileLabel.call(this);
        },
        profileDescription() {
            return this.profileIndex() < 0 ? copy.profiles['move-custom-help'] : controls.profileDescription.call(this);
        },
        profileScope(plan) {
            if (!plan) return null;
            return !this.reservationStates ? plan
                : Object.fromEntries(Object.keys(this.reservationStates).map(name => [name, plan[name]]));
        },
        profileAvailable(index) {
            const status = this.destinationStatus;
            if (!status?.configured || status.environment_reservations !== true
                || this.resourceLoading || this.profileError || !this.editablePlan || !this.reservationStates) return false;
            const proposed = this.sizeProfiles[['lightweight', 'standard', 'expanded'][index]];
            if (!proposed) return false;
            const total = reservationTotals(proposed, this.reservationStates, true);
            total.disk_mb = reservationTotals(this.editablePlan, this.reservationStates, true).disk_mb;
            return total.cpu_millis <= status.remaining.cpu_millis && total.memory_mb <= status.remaining.memory_mb
                && (total.disk_mb === 0 || status.disk_quota_supported) && total.disk_mb <= status.disk_remaining_mb;
        },
        profilesChecked() {
            return !!this.destinationStatus && !this.resourceLoading;
        },
        invalidateResources() {
            this.request++;
            this.resources = null;
            this.resourcesApproved = false;
            this.resourceError = '';
            this.resourceLoading = false;
            this.destinationStatus = null;
            this.reservationStates = null;
        },
        applyProfile(index) {
            controls.applyProfile.call(this, index);
            if (this.profileError) return;
            this.sizingMode = 'profile';
            this.invalidateResources();
            return this.loadResources();
        },
        allocateToFit() {
            this.sizingMode = 'fit';
            this.invalidateResources();
            return this.loadResources();
        },
        async loadResources() {
            const request = ++this.request;
            this.resources = null;
            this.resourcesApproved = false;
            this.resourceError = '';
            this.resourceLoading = false;
            this.destinationStatus = null;
            this.reservationStates = null;
            if (!this.destination) return;
            if (this.sizingMode === 'profile' && !validResourcePlan(this.editablePlan)) {
                this.resourceError = copy['invalid-plan'];
                return;
            }
            const selectedPlan = this.sizingMode === 'profile' ? JSON.stringify(this.editablePlan) : null;
            this.resourceLoading = true;
            try {
                const url = new URL(endpoint, window.location.href);
                url.searchParams.set('worker_connection_id', this.destination);
                if (selectedPlan) url.searchParams.set('resource_plan', selectedPlan);
                if (this.sizingMode === 'fit') url.searchParams.set('fit', '1');
                const response = await fetch(url, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
                if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                    throw new Error(copy['move-failed']);
                }
                const body = await response.json();
                if (request !== this.request) return;
                if (body.status != null) {
                    if (!validResourceCapacity(body.status) || !validReservationStates(body.reservation_states)) {
                        throw new Error(copy['invalid-response']);
                    }
                    this.destinationStatus = body.status;
                    this.reservationStates = body.reservation_states;
                    this.setSizeProfiles(body.profiles);
                }
                if (!response.ok) throw new Error(Object.values(body.errors || {}).flat().join(' ') || body.message || copy['move-failed']);
                if (!this.destinationStatus || !this.reservationStates || !validResourcePlan(body.resource_plan) || !validResourcePlan(body.source_plan)
                    || Object.keys(body.source_plan).length !== names.length || !names.every(name => name in body.source_plan && name in body.resource_plan)
                    || Object.keys(body.resource_plan).length !== names.length
                    || !Object.keys(this.reservationStates).every(name => name in body.resource_plan)
                    || typeof body.resources_changed !== 'boolean'
                    || typeof body.resource_fingerprint !== 'string' || !/^[0-9a-f]{64}$/.test(body.resource_fingerprint)) {
                    throw new Error(copy['invalid-response']);
                }
                if (selectedPlan && JSON.stringify(body.resource_plan) !== selectedPlan) throw new Error(copy['invalid-response']);
                this.resources = body;
                this.editablePlan = JSON.parse(JSON.stringify(body.resource_plan));
            } catch (error) {
                console.error('Loading destination resource plan failed.', error);
                if (request === this.request) this.resourceError = error.message || copy['move-failed'];
            } finally {
                if (request === this.request) this.resourceLoading = false;
            }
        },
    };
};

window.siteResourcePlan = siteResourcePlan;
window.portalSizePicker = portalSizePicker;
window.environmentSizeCatalog = environmentSizeCatalog;
window.environmentResourceAllocation = environmentResourceAllocation;
window.siteMigrationResources = siteMigrationResources;
