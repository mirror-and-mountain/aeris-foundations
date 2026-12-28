import {usableCapacity} from './provider-sizes.js';
import {environmentCapacity, applicationRuntimeLimit} from './environment-capacity.js';

const dnsOverhead = {cpu_millis: 100, memory_mb: 64};
const portalOverhead = {cpu_millis: 500, memory_mb: 1024};
const environments = ['production', 'staging', 'development'];

function minimumMachineDimension(required, field) {
    const capacity = value => usableCapacity(field === 'cpu_millis'
        ? {cpu_cores: value, memory_gb: 1}
        : {cpu_cores: 1, memory_gb: value})[field];
    let high = 1;
    while (capacity(high) < required) high *= 2;
    let low = 1;
    while (low < high) {
        const middle = Math.floor((low + high) / 2);
        if (capacity(middle) >= required) high = middle;
        else low = middle + 1;
    }
    return low;
}

/**
 * Estimate an installed Linux worker's site budget and minimum host size.
 *
 * @param {Object<string, Array<object>>} sizes Current environment size catalog.
 * @returns {object} Reactive calculator state.
 */
export function capacityCalculator(sizes) {
    return {
        sizes,
        mode: 'dedicated',
        plans: 2,
        portal: false,
        selections: {production: '', staging: '', development: ''},
        get result() {
            const count = this.mode === 'dedicated' ? 1 : Number(this.plans);
            if (!['dedicated', 'shared'].includes(this.mode)
                || !Number.isInteger(count) || count < 1 || count > 1000) return null;
            const demand = {cpu_millis: 0, memory_mb: 0};
            const application = [];
            let selected = 0;
            for (const environment of environments) {
                const id = this.selections[environment];
                if (!id) continue;
                const size = this.sizes[environment]?.find(item => item.id === id);
                if (!size || !['cpu_millis', 'memory_mb'].every(field =>
                    Number.isSafeInteger(size[field]) && size[field] > 0)) return null;
                selected++;
                const runtime = applicationRuntimeLimit(size.allocation);
                if (runtime) application.push({environment, name: size.name, ...runtime});
                const cost = environmentCapacity(size, dnsOverhead);
                for (const field of Object.keys(demand)) demand[field] += cost[field] * count;
            }
            if (selected === 0 || !Object.values(demand).every(Number.isSafeInteger)) return null;
            const budget = Object.fromEntries(Object.entries(demand)
                .map(([field, value]) => [field, Math.ceil(value * 10 / 9)]));
            const machine = {
                cpu_cores: minimumMachineDimension(budget.cpu_millis + (this.portal ? portalOverhead.cpu_millis : 0), 'cpu_millis'),
                memory_gb: minimumMachineDimension(budget.memory_mb + (this.portal ? portalOverhead.memory_mb : 0), 'memory_mb'),
            };
            return {demand, budget, machine, application};
        },
    };
}

if (typeof window !== 'undefined') {
    window.capacityCalculator = capacityCalculator;
}
