let currentRoot = null;
let messages = new Map();
let dismissed = new Set();
let returnFocus = null;
let statusSource = 'request';
let sourceStatuses = new Map();

const root = () => document.querySelector('[data-page-notices]');
const uniqueMessages = () => [...new Set([...messages.values()].flat())].filter(message => !dismissed.has(message));

function render() {
    const region = root();
    if (!region) return;
    const errors = uniqueMessages();
    region.querySelector('[data-notice-error]').hidden = errors.length === 0;
    const summary = region.querySelector('[data-notice-summary]');
    if (summary.textContent !== (errors[0] || '')) summary.textContent = errors[0] || '';
    const list = region.querySelector('[data-notice-details]');
    if (list && JSON.stringify([...list.children].map(item => item.textContent)) !== JSON.stringify(errors)) {
        list.replaceChildren(...errors.map(message => {
            const item = document.createElement('li');
            item.textContent = message;
            return item;
        }));
    }
    if (!errors.length) region.querySelector('[data-notice-dialog]')?.close();
}

function openDetails() {
    const dialog = root()?.querySelector('[data-notice-dialog]');
    if (!dialog || dialog.open || !uniqueMessages().length) return;
    returnFocus = document.activeElement === document.body ? root().querySelector('[data-notice-open]') : document.activeElement;
    dialog.showModal();
}

window.aerisNotify = ({source = 'action', type = 'error', message, open = false, reload = false}) => {
    const region = root();
    if (!region) throw new Error('The page notification region is unavailable.');
    if (type === 'clear') {
        messages.delete(source);
        if (statusSource === source) region.querySelector('[data-notice-status]').hidden = true;
        render();
        return;
    }
    if (type === 'error') {
        if (statusSource === source) region.querySelector('[data-notice-status]').hidden = true;
        const values = (Array.isArray(message) ? message : [message]).filter(Boolean);
        values.forEach(value => dismissed.delete(value));
        messages.set(source, values);
        render();
        if (open) openDetails();
        return;
    }
    messages.delete(source);
    render();
    const status = region.querySelector('[data-notice-status]');
    statusSource = source;
    status.hidden = !message;
    status.classList.toggle('success', type === 'success');
    status.classList.toggle('warning', type === 'warning');
    region.querySelector('[data-notice-status-text]').textContent = message || '';
    region.querySelector('[data-notice-reload]').hidden = !reload;
};

window.aerisRefreshNotices = page => {
    for (const payload of page.querySelectorAll('[data-notice-source]')) {
        const data = JSON.parse(payload.textContent);
        const previous = messages.get(data.source) || [];
        data.messages.filter(message => !previous.includes(message)).forEach(message => dismissed.delete(message));
        messages.set(data.source, data.messages);
        if (typeof data.status === 'string' && data.status && sourceStatuses.get(data.source) !== data.status) {
            window.aerisNotify({source: data.source, type: 'success', message: data.status});
        }
        if (data.status !== undefined) sourceStatuses.set(data.source, data.status);
    }
    render();
};

function initialize() {
    const region = root();
    if (!region || region === currentRoot) return;
    currentRoot = region;
    dismissed = new Set();
    returnFocus = null;
    statusSource = 'request';
    sourceStatuses = new Map();
    messages = new Map([['request', JSON.parse(region.querySelector('[data-notice-request]').textContent)]]);
    window.aerisRefreshNotices(document);
    if (messages.get('request').length) openDetails();
}

document.addEventListener('click', event => {
    const button = event.target.closest('[data-notice-open], [data-notice-close], [data-notice-dismiss]');
    if (!button) return;
    if (button.hasAttribute('data-notice-open')) openDetails();
    else if (button.hasAttribute('data-notice-close')) root().querySelector('[data-notice-dialog]')?.close();
    else if (button.dataset.noticeDismiss === 'error') {
        uniqueMessages().forEach(message => dismissed.add(message));
        render();
    } else root().querySelector('[data-notice-status]').hidden = true;
});

document.addEventListener('close', event => {
    if (!event.target.matches('[data-notice-dialog]')) return;
    if (returnFocus?.isConnected) returnFocus.focus();
    returnFocus = null;
}, true);

document.addEventListener('DOMContentLoaded', initialize);
document.addEventListener('livewire:navigated', initialize);
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('morph.updated', ({el}) => {
        if (el.matches('[data-notice-source]')) window.aerisRefreshNotices(document);
    });
    if (document.readyState !== 'loading') initialize();
});
