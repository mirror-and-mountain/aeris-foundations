import assert from 'node:assert/strict';
import test from 'node:test';
import {customerPlanForm, formatPlanPrice} from '../../resources/js/customer-plan-form.js';

test('plan changes select an available billing period and update the summary', () => {
    const form = customerPlanForm([
        {id: 1, currency: 'GBP', monthly: 1000, yearly: null, environments: [{name: 'Production', size: 'Standard'}]},
        {id: 2, currency: 'JPY', monthly: null, yearly: 500, environments: []},
    ], '', '', '', '');
    form.selected = '1';
    form.choosePlan();
    assert.equal(form.period, 'monthly');
    assert.match(form.price, /10[.,]00/);
    assert.equal(form.plan.environments[0].size, 'Standard');
    form.selected = '2';
    form.choosePlan();
    assert.equal(form.period, 'yearly');
    assert.match(form.price, /500/);
    form.selected = '';
    form.choosePlan();
    assert.equal(form.period, '');
    assert.equal(form.price, '');
});

test('price formatting uses Stripe charge minor units including special currencies', () => {
    assert.match(formatPlanPrice(1000, 'GBP'), /10[.,]00/);
    assert.match(formatPlanPrice(500, 'JPY'), /500/);
    assert.match(formatPlanPrice(500, 'ISK'), /5[.,]00/);
});

test('checkout prices follow the portal region without changing the currency or amount', () => {
    assert.equal(formatPlanPrice(123456, 'USD', 'en-GB'), 'US$1,234.56');
    assert.equal(formatPlanPrice(123456, 'USD', 'en-US'), '$1,234.56');
});

test('short name follows the title until edited', () => {
    const form = customerPlanForm([], '', '', '', '');
    form.title = 'This Is A Site!';
    form.formatShortName();
    assert.equal(form.slug, 'this-is-a-site');
    form.slugEdited = true;
    form.slug = 'custom-name';
    form.title = 'Changed title';
    form.formatShortName();
    assert.equal(form.slug, 'custom-name');
});

test('keeps an available location and otherwise picks the first available one', () => {
    const form = customerPlanForm([
        {id: 1, monthly: 100, yearly: null, locations: [{id: 3, name: 'London', available: false}, {id: 4, name: 'New York', available: true}]},
        {id: 2, monthly: 100, yearly: null, locations: [{id: 3, name: 'London', available: true}, {id: 4, name: 'New York', available: true}]},
    ], '1', 'monthly', '', '', '3');
    form.choosePlan();
    assert.equal(form.location, '4');
    assert.equal(form.locationName, 'New York');
    form.selected = '2';
    form.choosePlan();
    assert.equal(form.location, '4');
    form.selected = '';
    form.choosePlan();
    assert.equal(form.location, '');
});

test('keeps an included application and otherwise picks the plan\'s first one', () => {
    const meros = {id: 'meros', label: 'Meros (WP)'};
    const laravel = {id: 'laravel', label: 'Laravel'};
    const form = customerPlanForm([
        {id: 1, monthly: 100, yearly: null, applications: [meros, laravel]},
        {id: 2, monthly: 100, yearly: null, applications: [meros]},
    ], '1', 'monthly', '', '', '', 'laravel');
    form.choosePlan();
    assert.equal(form.application, 'laravel');
    assert.equal(form.applicationName, 'Laravel');
    form.selected = '2';
    form.choosePlan();
    assert.equal(form.application, 'meros');
    form.selected = '';
    form.choosePlan();
    assert.equal(form.application, '');
    assert.equal(form.applicationName, '');
});
