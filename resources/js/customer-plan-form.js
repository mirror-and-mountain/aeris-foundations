const zeroDecimal = new Set(['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF']);

export function formatPlanPrice(amount, currency, locale) {
    const digits = zeroDecimal.has(currency) ? 0 : 2;
    return new Intl.NumberFormat(locale, {
        style: 'currency', currency, minimumFractionDigits: digits, maximumFractionDigits: digits,
    }).format(amount / (digits === 0 ? 1 : 100));
}

export function customerPlanForm(plans, selected, period, title, slug, location = '', application = '') {
    return {
        plans, selected: String(selected), period, title, slug, slugEdited: Boolean(slug), location: String(location ?? ''), application: String(application ?? ''),
        get plan() {
            return this.plans.find(plan => String(plan.id) === this.selected) ?? null;
        },
        get locations() {
            return this.plan?.locations ?? [];
        },
        get applications() {
            return this.plan?.applications ?? [];
        },
        get requiresAdministrator() {
            return this.applications.find(application => application.id === this.application)?.administrator ?? false;
        },
        get applicationName() {
            return this.applications.find(application => application.id === this.application)?.label ?? '';
        },
        get locationName() {
            return this.locations.find(location => String(location.id) === this.location)?.name ?? '';
        },
        get price() {
            return this.plan && this.plan[this.period] != null
                ? formatPlanPrice(this.plan[this.period], this.plan.currency, globalThis.document?.documentElement.lang || undefined) : '';
        },
        choosePlan() {
            if (!this.plan) {
                this.period = '';
            } else if (this.plan[this.period] == null) {
                this.period = this.plan.monthly != null ? 'monthly' : 'yearly';
            }
            if (!this.locations.some(location => location.available && String(location.id) === this.location)) {
                this.location = String(this.locations.find(location => location.available)?.id ?? '');
            }
            if (!this.applications.some(application => application.id === this.application)) {
                this.application = this.applications[0]?.id ?? '';
            }
        },
        formatShortName() {
            if (!this.slugEdited) {
                this.slug = this.title.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 41);
            }
        },
    };
}

if (typeof window !== 'undefined') {
    window.customerPlanForm = customerPlanForm;
}
