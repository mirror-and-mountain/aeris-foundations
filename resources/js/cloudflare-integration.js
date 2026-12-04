window.cloudflareIntegration = options => ({
    ...options,
    testingConnection: false,
    verification: '',
    connectionChecks: {},
    connectionError: '',
    disconnecting: false,
    resetConnectionTest() {
        this.verification = '';
        this.connectionChecks = {};
        this.connectionError = '';
    },
    async testConnection() {
        if (this.testingConnection || !this.$refs.connection.reportValidity()) return;
        this.resetConnectionTest();
        const data = new FormData(this.$refs.connection);
        data.delete('verification');
        this.testingConnection = true;
        window.aerisNotify({source: 'cloudflare-connection', type: 'clear'});
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 30000);
        try {
            const response = await fetch(this.testConnectionUrl, {
                method: 'POST', headers: {Accept: 'application/json'},
                credentials: 'same-origin', body: data, signal: controller.signal,
            });

            if (response.redirected) throw new Error(this.copy.session);
            if (!response.headers.get('content-type')?.includes('application/json')) throw new Error(this.copy.unexpected);
            const result = await response.json();
            if (!response.ok) throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || this.copy.failed);
            if (typeof result.verified !== 'boolean'
                || !['domains', 'storage'].every(service => typeof result.checks?.[service]?.ok === 'boolean' && typeof result.checks[service].message === 'string')
                || (result.verified && (!Object.values(result.checks).every(check => check.ok) || typeof result.verification !== 'string' || result.verification.length !== 64))) {
                throw new Error(this.copy.invalid);
            }
            this.connectionChecks = result.checks;
            if (result.verified) this.verification = result.verification;
            const failed = Object.values(result.checks).filter(check => !check.ok).map(check => check.message);
            window.aerisNotify({
                source: 'cloudflare-connection', type: failed.length ? 'error' : 'success',
                message: failed.length ? failed : Object.values(result.checks).map(check => check.message).join(' '),
                open: failed.length > 0,
            });
        } catch (error) {
            console.error('Cloudflare connection testing failed.', error);
            this.connectionError = error.name === 'AbortError'
                ? this.copy.timeout
                : error.message;
            window.aerisNotify({source: 'cloudflare-connection', message: this.connectionError, open: true});
        } finally {
            clearTimeout(timeout);
            this.testingConnection = false;
        }
    },
});

window.cloudflareWorkerCompatibility = options => ({
    ...options,
    checking: false,
    request: 0,
    async checkWorker() {
        const worker = this.selectedWorker;
        const request = ++this.request;
        if (!worker || !this.workers[worker] || this.workers[worker].mode !== 'cloudflare') {
            this.checking = false;
            return;
        }
        this.checking = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(this.workers[worker].url, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                headers: {Accept: 'application/json', 'X-CSRF-TOKEN': this.csrf},
            });
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error(this.copy.refresh);
            }
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || this.copy.failed);
            if (![true, false, null].includes(result.compatible) || typeof result.message !== 'string'
                || !['local', 'cloudflare'].includes(result.mode) || typeof result.operational !== 'boolean'
                || typeof result.routing_message !== 'string') {
                throw new Error(this.copy.invalid);
            }
            if (request === this.request) Object.assign(this.workers[worker], result);
        } catch (error) {
            console.error('Worker domain compatibility check failed.', error);
            if (request === this.request) Object.assign(this.workers[worker], {
                compatible: null, checked_at: null, operational: false,
                routing_message: error.name === 'AbortError' ? this.copy.timeout : error.message,
            });
        } finally {
            clearTimeout(timeout);
            if (request === this.request) this.checking = false;
        }
    },
});
