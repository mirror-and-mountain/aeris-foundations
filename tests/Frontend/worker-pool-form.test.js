import test from 'node:test';
import assert from 'node:assert/strict';
import {workerPoolForm} from '../../resources/js/worker-pool-form.js';

const options = () => ({
    sizes: [{id: 1, usage: 'shared', label: 'Small'}, {id: 2, usage: 'dedicated', label: 'Large'}],
    locations: [{id: 10, name: 'London'}, {id: 11, name: 'New York'}],
    profiles: [{id: 5, provider_size_id: 1, location_id: 10}, {id: 6, provider_size_id: 1, location_id: 11}],
    taken: ['1:10'],
});

test('machine size sets the hosting setup and filters profiles by location', () => {
    const form = workerPoolForm({...options(), sizeId: 1, locationId: 11});

    assert.equal(form.mode, 'shared');
    assert.deepEqual(form.matchingProfiles.map(profile => profile.id), [6]);
    form.sizeId = '2';
    assert.equal(form.mode, 'dedicated');
    assert.deepEqual(form.matchingProfiles, []);
});

test('a location that already has a pool for the size is cleared', () => {
    const form = workerPoolForm({...options(), sizeId: 2, locationId: 10});

    assert.equal(form.locationTaken('10'), false);
    form.sizeId = '1';
    form.select();
    assert.equal(form.locationId, '');
});

test('the suggested name follows the selection until the operator edits it', () => {
    const form = workerPoolForm({...options(), sizeId: 2, locationId: 10});

    form.select();
    assert.equal(form.name, 'Large · London');
    form.nameEdited = true;
    form.locationId = '11';
    form.select();
    assert.equal(form.name, 'Large · London');
});
