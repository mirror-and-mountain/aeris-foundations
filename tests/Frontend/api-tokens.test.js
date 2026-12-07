import assert from 'node:assert/strict';
import test from 'node:test';

const listeners = new Map();
globalThis.window = {
    addEventListener: (name, handler) => listeners.set(name, handler),
    removeEventListener: name => listeners.delete(name),
    location: {reload() {}},
};
globalThis.document = {
    addEventListener: (name, handler) => listeners.set(name, handler),
    removeEventListener: name => listeners.delete(name),
};
globalThis.FormData = class {};
const {portalApiTokens} = await import('../../resources/js/api-tokens.js');
const secret = 'aeris_' + 'a'.repeat(64);
const response = result => ({ok:true, redirected:false, headers:new Headers({'Content-Type':'application/json'}), json:async () => result});
const setup = () => {
    const component = portalApiTokens({'issue-failed':'Issue could not be confirmed'});
    const input = {value:''};
    let opened = 0;
    component.$refs = {secret:{showModal(){opened++;}, close(){}, querySelector(){return input;}}};
    component.init();
    const form = {action:'/tokens', closest:() => ({close(){}}), reset(){}};
    return {component, form, input, opened:() => opened};
};

test('plaintext is ephemeral and cleared synchronously before page caching or navigation', async () => {
    const {component, form, input, opened} = setup();
    globalThis.fetch = async () => response({secret});
    await component.issue(form);
    assert.equal(component.secret, secret);
    assert.equal(opened(), 1);
    input.value = secret;
    listeners.get('pagehide')();
    assert.equal(component.secret, '');
    assert.equal(input.value, '');
    component.destroy();
    assert.equal(listeners.size, 0);
});

test('a late issuance cannot reveal a secret after leaving the page', async () => {
    const {component, form, opened} = setup();
    let resolve;
    globalThis.fetch = () => new Promise(done => {resolve = done;});
    const pending = component.issue(form);
    listeners.get('livewire:navigating')();
    resolve(response({secret}));
    await pending;
    assert.equal(component.secret, '');
    assert.equal(opened(), 0);
    assert.equal(component.busy, false);
    component.destroy();
});

test('authentication redirects and validation errors remain explicit rather than showing success', async () => {
    const {component, form, opened} = setup();
    globalThis.fetch = async () => ({...response({}), redirected:true});
    await component.issue(form);
    assert.equal(component.error, 'Issue could not be confirmed');
    assert.equal(component.secret, '');
    globalThis.fetch = async () => ({...response({errors:{abilities:['Select a permission']}}), ok:false});
    await component.issue(form);
    assert.equal(component.error, 'Select a permission');
    assert.equal(opened(), 0);
    component.destroy();
});
