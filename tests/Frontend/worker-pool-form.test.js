import test from 'node:test';
import assert from 'node:assert/strict';
import {workerPoolForm} from '../../resources/js/worker-pool-form.js';

test('provider usage determines the available hosting setup', () => {
    const form = workerPoolForm([
        {id: 1, usage: 'shared'},
        {id: 2, usage: 'dedicated-site'},
        {id: 3, usage: 'dedicated-site'},
    ], 'dedicated-site', 2);

    assert.equal(form.allowsMode('dedicated-site'), true);
    assert.equal(form.allowsMode('shared'), false);
    form.changeProvider('1');
    assert.equal(form.mode, 'shared');
    assert.equal(form.allowsMode('shared'), true);
    assert.equal(form.allowsMode('dedicated-site'), false);
    form.changeProvider('3');
    assert.equal(form.mode, 'dedicated-site');
    form.changeProvider('');
    assert.equal(form.providerId, '');
    assert.equal(form.mode, 'dedicated-site');
    assert.equal(form.allowsMode('shared'), true);
    assert.equal(form.allowsMode('dedicated-organization'), true);
});
