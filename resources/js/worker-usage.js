export const workerUsage = (endpoint, copy) => ({
    endpoint,
    copy,
    rows: {},
    loading: false,
    checked: false,
    error: '',
    async refresh() {
        if (this.loading) return;
        this.loading = true;
        this.error = '';
        this.checked = false;
        this.rows = {};
        try {
            const response = await fetch(this.endpoint, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) throw new Error(this.copy.failed);
            const body = await response.json();
            if (!response.ok) throw new Error(body.message || this.copy.failed);
            if (!Array.isArray(body.environments)) throw new Error(this.copy.invalid);
            this.rows = Object.fromEntries(body.environments.map(row => [row.slug, row]));
            this.checked = true;
        } catch (error) {
            console.error('Loading worker usage failed.', error);
            this.error = error.message || this.copy.failed;
        } finally {
            this.loading = false;
        }
    },
    display(slug, environment) {
        const row = this.rows[slug];
        if (!this.checked) return this.copy['not-checked'];
        if (!row || row.environment !== environment) return this.copy.unavailable;
        return `${row.cpu_percent.toFixed(1)}% / ${(row.memory_bytes / 1048576).toFixed(1)} MiB`;
    },
});

window.workerUsage = workerUsage;
