export const portalWebhookSecret = (url, csrf, copy) => ({
    secret: '',
    busy: false,
    copied: false,
    error: '',
    clear: null,
    init() {
        this.clear = () => { this.secret = ''; this.copied = false; };
        window.addEventListener('pagehide', this.clear);
    },
    destroy() {
        this.clear();
        window.removeEventListener('pagehide', this.clear);
    },
    async toggle() {
        if (this.secret !== '') {
            this.clear();
            return;
        }
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        try {
            const response = await fetch(url, {
                method: 'POST', cache: 'no-store',
                headers: {Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest'},
            });
            const result = response.ok && response.headers.get('content-type')?.includes('application/json')
                ? await response.json() : null;
            if (typeof result?.secret !== 'string' || !/^aeris_wh_[a-f0-9]{64}$/.test(result.secret)) {
                throw new Error(copy['reveal-failed']);
            }
            this.secret = result.secret;
        } catch (error) {
            this.error = error instanceof Error ? error.message : copy['reveal-failed'];
        } finally {
            this.busy = false;
        }
    },
    async copySecret() {
        if (this.secret === '') return;
        await navigator.clipboard.writeText(this.secret);
        this.copied = true;
        setTimeout(() => { this.copied = false; }, 2000);
    },
});

window.portalWebhookSecret = portalWebhookSecret;
