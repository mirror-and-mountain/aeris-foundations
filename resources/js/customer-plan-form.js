const zeroDecimal = new Set(['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF']);

export function formatPlanPrice(amount, currency) {
    const digits = zeroDecimal.has(currency) ? 0 : 2;
    return new Intl.NumberFormat(undefined, {
        style: 'currency', currency, minimumFractionDigits: digits, maximumFractionDigits: digits,
    }).format(amount / (digits === 0 ? 1 : 100));
}

export function customerPlanForm(plans, selected, period, title, slug) {
    return {
        plans, selected: String(selected), period, title, slug, slugEdited: Boolean(slug),
        get plan() {
            return this.plans.find(plan => String(plan.id) === this.selected) ?? null;
        },
        get price() {
            return this.plan && this.plan[this.period] != null
                ? formatPlanPrice(this.plan[this.period], this.plan.currency) : '';
        },
        choosePlan() {
            if (!this.plan) {
                this.period = '';
            } else if (this.plan[this.period] == null) {
                this.period = this.plan.monthly != null ? 'monthly' : 'yearly';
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
