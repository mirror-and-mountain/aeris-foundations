export const portalApiTokens = copy => ({
    secret: '',
    busy: false,
    active: true,
    error: '',
    clearSecret: null,
    restorePage: null,
    init() {
        this.clearSecret = () => {
            this.active = false;
            this.secret = '';
            const input = this.$refs.secret?.querySelector('input');
            if (input) input.value = '';
            this.$refs.secret?.close();
        };
        this.restorePage = event => { if (event.persisted) window.location.reload(); };
        window.addEventListener('pagehide', this.clearSecret);
        window.addEventListener('pageshow', this.restorePage);
        document.addEventListener('livewire:navigating', this.clearSecret);
    },
    destroy() {
        this.clearSecret();
        window.removeEventListener('pagehide', this.clearSecret);
        window.removeEventListener('pageshow', this.restorePage);
        document.removeEventListener('livewire:navigating', this.clearSecret);
    },
    async issue(form) {
        if (this.busy || !this.active) return;
        this.busy = true;
        this.error = '';
        this.secret = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form),
                headers: {Accept: 'application/json'}, cache: 'no-store',
            });
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error(copy['issue-failed']);
            }
            const result = await response.json();
            if (!this.active) return;
            if (!response.ok) {
                throw new Error(result.errors ? Object.values(result.errors).flat().join(' ') : copy['issue-failed']);
            }
            if (typeof result.secret !== 'string' || !/^aeris_[a-f0-9]{64}$/.test(result.secret)) {
                throw new Error(copy['issue-failed']);
            }
            form.closest('dialog').close();
            form.reset();
            this.secret = result.secret;
            this.$refs.secret.showModal();
        } catch (error) {
            this.error = error instanceof Error ? error.message : copy['issue-failed'];
        } finally {
            this.busy = false;
        }
    },
    dismissSecret() {
        this.clearSecret();
        window.location.reload();
    },
});

window.portalApiTokens = portalApiTokens;
