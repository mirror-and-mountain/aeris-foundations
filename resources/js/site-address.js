window.siteAddress = options => ({
    ...options,
    checking: false,
    setupHtml: '',
    setupMessage: '',
    setupError: '',
    replaceConfirmed: false,
    get needsSetup() {
        return this.selection !== '' && !this.configured.includes(this.selection);
    },
    get needsCheck() {
        return this.configured.includes(this.selection) && !this.usable.includes(this.selection);
    },
    get customSelected() {
        return this.custom.includes(this.selection);
    },
    get hasSetup() {
        return Boolean(this.connections[this.selection]);
    },
    get replacesSetup() {
        return Boolean(this.replacements[this.selection]);
    },
    async openSetup() {
        if (this.checking || !this.customSelected) return;
        const saved = this.connections[this.selection];
        this.setupHtml = saved?.html || '';
        this.setupMessage = '';
        this.setupError = '';
        this.replaceConfirmed = false;
        this.$refs.domainSetup.showModal();
    },
    async checkDomain() {
        if (this.checking || !this.customSelected) return;
        if (!this.hasSetup && this.replacesSetup && !this.replaceConfirmed) return;
        const url = this.selection;
        this.checking = true;
        this.setupError = '';
        this.setupMessage = '';
        // A failed or interrupted recheck must not leave the old readiness enabled.
        this.usable = this.usable.filter(address => address !== url);
        window.aerisNotify({source: this.noticeSource, type: 'clear'});
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 90000);
        try {
            const response = await fetch(this.prepareUrl, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf},
                body: JSON.stringify({
                    expected_url: this.expectedUrl, public_url: url,
                    action: this.hasSetup ? 'check' : 'prepare',
                    replace_setup: !this.hasSetup && this.replaceConfirmed ? this.replacements[url] : null,
                }),
            });
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error(this.copy.session);
            }
            const result = await response.json();
            if (result.public_url === url && typeof result.html === 'string'
                && typeof result.prepared === 'boolean' && typeof result.ready === 'boolean' && typeof result.message === 'string') {
                this.setupHtml = result.html;
                if (result.prepared) {
                    if (!this.configured.includes(url)) this.configured.push(url);
                    this.connections[url] = {html: result.html};
                }
                if (response.ok && result.ready) this.usable.push(url);
                this.updateLabel(url);
            } else if (response.ok) {
                throw new Error(this.copy.invalid);
            }
            if (!response.ok) {
                throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || this.copy.failed);
            }
            this.setupMessage = result.message;
            window.aerisNotify({source: this.noticeSource, type: 'success', message: result.message});
        } catch (error) {
            console.error('Domain connection check failed.', error);
            this.setupError = error.name === 'AbortError' ? this.copy.timeout : error.message;
            window.aerisNotify({source: this.noticeSource, message: this.setupError});
        } finally {
            clearTimeout(timeout);
            this.updateLabel(url);
            this.checking = false;
        }
    },
    updateLabel(url) {
        const option = [...this.$refs.addressSelect.options].find(option => option.value === url);
        if (option) option.textContent = `${url} (${this.copy[this.usable.includes(url) ? 'custom' : (this.configured.includes(url) ? 'check-required' : 'setup-required')]})`;
    },
    init() {
        if (this.reopen && this.customSelected) this.$nextTick(() => this.openSetup());
    },
});
