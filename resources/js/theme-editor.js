window.themeEditorOpening = (statusUrl, copy) => ({
    timer: null,
    deadline: Date.now() + 600000,
    error: '',
    init() { this.check(); },
    async check() {
        try {
            const response = await fetch(statusUrl, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                signal: AbortSignal.timeout(15000),
            });

            if (!response.ok || response.redirected) throw new Error('Editor status request failed: ' + response.status);
            const status = await response.json();
            if (status.state === 'ready') {
                this.$refs.continue.submit();
                return;
            }
            if (status.state !== 'starting' || status.error) {
                this.error = copy.failed;
                return;
            }
            if (Date.now() > this.deadline) {
                this.error = copy.timeout;
                return;
            }
            this.timer = setTimeout(() => this.check(), 2000);
        } catch (error) {
            console.error('Theme editor preparation could not be checked.', error);
            this.error = copy.unavailable;
        }
    },
    destroy() { clearTimeout(this.timer); },
});

window.themeEditorIdle = (statusUrl, initialStatus, copy) => ({
    status: initialStatus,
    now: Date.now(),
    timer: null,
    clock: null,
    error: '',
    wasOpen: initialStatus.state !== 'stopped',
    destroyed: false,
    get remaining() {
        return this.status.idle_expires_at ? Math.ceil((Date.parse(this.status.idle_expires_at) - this.now) / 1000) : null;
    },
    get warning() {
        return this.status.state === 'ready' && this.remaining !== null && this.remaining <= this.status.idle_warning_seconds;
    },
    get message() {
        if (this.status.state === 'stopped' && this.wasOpen) return copy.closed;
        if (this.status.state === 'failed') return copy.failed;
        if (!this.warning) return '';
        if (this.remaining <= 0) return copy.expired;
        const minutes = Math.ceil(this.remaining / 60);
        return (minutes === 1 ? copy.minute : copy.minutes).replace(':minutes', String(minutes));
    },
    init() {
        this.clock = setInterval(() => { this.now = Date.now(); }, 1000);
        this.check();
    },
    async check() {
        try {
            const response = await fetch(statusUrl, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                signal: AbortSignal.timeout(15000),
            });
            if (!response.ok || response.redirected) throw new Error('Editor status request failed: ' + response.status);
            const status = await response.json();
            if (!['stopped', 'starting', 'ready', 'failed'].includes(status.state)) throw new Error('Invalid editor status.');
            if (this.destroyed) return;
            this.status = status;
            this.wasOpen ||= status.state !== 'stopped';
            this.now = Date.now();
            this.error = '';
        } catch (error) {
            if (!this.destroyed) {
                console.error('Theme editor idle status could not be checked.', error);
                this.error = copy.unavailable;
            }
        } finally {
            if (!this.destroyed) this.timer = setTimeout(() => this.check(), 15000);
        }
    },
    destroy() {
        this.destroyed = true;
        clearTimeout(this.timer);
        clearInterval(this.clock);
    },
});
