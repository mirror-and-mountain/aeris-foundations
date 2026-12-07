import assert from 'node:assert/strict';
import test from 'node:test';

const storage = new Map();
globalThis.window = {};
globalThis.localStorage = {getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value)};
const {THEME_KEY, SIDEBAR_KEY, normalizeThemeMode, resolveTheme, applyTheme} = await import('../../resources/js/theme.js');

const fakeRoot = () => {
    const classes = new Set();
    return {classes, style: {}, classList: {toggle: (name, force) => force ? classes.add(name) : classes.delete(name)}};
};

const shell = (prefersDark = false) => {
    globalThis.document = {documentElement: fakeRoot()};
    const listeners = [];
    globalThis.matchMedia = () => ({matches: prefersDark, addEventListener: (event, listener) => listeners.push(listener), removeEventListener() {}});
    return Object.assign(window.portalShell(), {listeners});
};

test('unknown theme modes fall back to the device setting', () => {
    assert.equal(normalizeThemeMode('dark'), 'dark');
    assert.equal(normalizeThemeMode('sepia'), 'system');
    assert.equal(normalizeThemeMode(null), 'system');
});

test('the system mode follows the device while explicit modes win', () => {
    assert.equal(resolveTheme('system', true), 'dark');
    assert.equal(resolveTheme('system', false), 'light');
    assert.equal(resolveTheme('light', true), 'light');
    assert.equal(resolveTheme('dark', false), 'dark');
});

test('applying a theme toggles the dark class and colour scheme', () => {
    const root = fakeRoot();
    applyTheme('dark', false, root);
    assert.ok(root.classes.has('dark'));
    assert.equal(root.style.colorScheme, 'dark');
    applyTheme('light', true, root);
    assert.ok(!root.classes.has('dark'));
    assert.equal(root.style.colorScheme, 'light');
});

test('the shell defaults to the device theme and persists explicit choices', () => {
    storage.clear();
    const portal = shell(true);
    portal.init();
    assert.equal(portal.themeMode, 'system');
    assert.ok(document.documentElement.classes.has('dark'));

    portal.setTheme('light');
    assert.equal(storage.get(THEME_KEY), 'light');
    assert.ok(!document.documentElement.classes.has('dark'));
});

test('the shell restores saved preferences and reacts to device changes', () => {
    storage.set(THEME_KEY, 'system');
    storage.set(SIDEBAR_KEY, 'true');
    const portal = shell(false);
    portal.init();
    assert.equal(portal.collapsed, true);
    assert.ok(!document.documentElement.classes.has('dark'));

    portal.colorScheme.matches = true;
    portal.listeners[0]();
    assert.ok(document.documentElement.classes.has('dark'));

    portal.toggleSidebar();
    assert.equal(storage.get(SIDEBAR_KEY), 'false');
});

test('closing mobile navigation restores focus only when it was open', () => {
    const portal = shell();
    portal.closeMobileNavigation();
    let focused = 0;
    portal.$refs = {mobileMenuToggle: {focus() { focused++; }}};

    portal.mobileOpen = true;
    portal.closeMobileNavigation();
    assert.equal(portal.mobileOpen, false);
    assert.equal(focused, 1);

    portal.closeMobileNavigation();
    assert.equal(focused, 1);
});
