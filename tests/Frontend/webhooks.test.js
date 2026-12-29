import assert from 'node:assert/strict';
import test from 'node:test';

const listeners = new Map();
globalThis.window = {
    addEventListener: (name, handler) => listeners.set(name, handler),
    removeEventListener: name => listeners.delete(name),
};
const {portalWebhookSecret} = await import('../../resources/js/webhooks.js');
const secret = 'aeris_wh_' + 'b'.repeat(64);
const copy = {'reveal-failed': 'Could not reveal'};
const response = result => ({ok: true, headers: new Headers({'Content-Type': 'application/json'}), json: async () => result});

test('reveals, hides and clears the secret before page caching', async () => {
    let request;
    globalThis.fetch = async (url, options) => { request = {url, options}; return response({secret}); };
    const component = portalWebhookSecret('/secret', 'token', copy);
    component.init();
    await component.toggle();
    assert.equal(component.secret, secret);
    assert.equal(request.options.headers['X-CSRF-TOKEN'], 'token');
    await component.toggle();
    assert.equal(component.secret, '');
    await component.toggle();
    listeners.get('pagehide')();
    assert.equal(component.secret, '');
});

test('rejects unexpected responses', async () => {
    globalThis.fetch = async () => response({secret: 'nope'});
    const component = portalWebhookSecret('/secret', 'token', copy);
    await component.toggle();
    assert.equal(component.secret, '');
    assert.equal(component.error, 'Could not reveal');
});
