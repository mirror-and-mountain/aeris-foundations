import './page-notices.js';
import './environment-actions.js';
import './theme-editor.js';
import './cloudflare-integration.js';
import './site-address.js';

window.environmentSync = (endpoints, oldSource, oldDestination, oldSelection, copy) => ({
    source: endpoints.some(endpoint => endpoint.name === oldSource) ? oldSource : (endpoints[0]?.name || ''),
    destination: endpoints.some(endpoint => endpoint.name === oldDestination) ? oldDestination : (endpoints[1]?.name || ''),
    theme: oldSelection.theme === undefined || ['1', 1, true].includes(oldSelection.theme),
    plugins: ['1', 1, true].includes(oldSelection.plugins),
    uploads: ['1', 1, true].includes(oldSelection.uploads),
    databaseMode: ['1', 1, true].includes(oldSelection.database) ? 'all' : (oldSelection.tables?.length ? 'tables' : 'none'),
    selectedTables: oldSelection.tables || [],
    tables: [],
    loading: false,
    tableError: '',
    busy: false,
    request: 0,
    get canSubmit() {
        return this.source && this.destination && this.source !== this.destination && !this.loading
            && (this.databaseMode !== 'tables' || (!this.tableError && this.selectedTables.length > 0))
            && (this.theme || this.plugins || this.uploads || this.databaseMode === 'all'
                || (this.databaseMode === 'tables' && !this.tableError && this.selectedTables.length > 0));
    },
    sourceChanged() {
        this.selectedTables = [];
        this.tables = [];
        this.tableError = '';
        this.request++;
        if (this.destination === this.source) this.destination = endpoints.find(endpoint => endpoint.name !== this.source)?.name || '';
        if (this.databaseMode === 'tables') this.loadTables();
    },
    databaseChanged() {
        if (this.databaseMode !== 'tables') {
            this.selectedTables = [];
            this.request++;
            this.loading = false;
        } else {
            this.loadTables();
        }
    },
    async loadTables() {
        const endpoint = endpoints.find(endpoint => endpoint.name === this.source);
        if (!endpoint) return;
        const text = key => copy[key];
        const withRetry = message => [message, text('retry')].filter(Boolean).join(' ');
        const request = ++this.request;
        this.loading = true;
        this.tableError = '';
        try {
            const response = await fetch(endpoint.tablesUrl, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
            if (response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error(text('load-failed'));
            }
            const result = await response.json();
            if (!response.ok) throw new Error(text('load-failed'));
            if (!Array.isArray(result.tables) || result.tables.some(table => typeof table !== 'string')) {
                throw new Error(text('invalid-tables'));
            }
            if (request !== this.request) return;
            this.tables = result.tables;
            this.selectedTables = this.selectedTables.filter(table => this.tables.includes(table));
            if (!this.tables.length) this.tableError = text('no-tables');
        } catch (error) {
            console.error('Loading source database tables failed.', error);
            if (request === this.request) {
                this.tableError = withRetry(error.message === text('invalid-tables')
                    ? text('invalid-tables') : text('load-failed'));
                window.aerisNotify({source: 'sync-tables', message: this.tableError, open: true});
            }
        } finally {
            if (request === this.request) {
                this.loading = false;
                if (!this.tableError) window.aerisNotify({source: 'sync-tables', type: 'clear'});
                else window.aerisNotify({source: 'sync-tables', message: this.tableError});
            }
        }
    },
    init() {
        if (this.databaseMode === 'tables') this.loadTables();
    },
});
import './contextual-help.js';
