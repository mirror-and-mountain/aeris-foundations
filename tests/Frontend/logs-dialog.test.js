import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

test('Escape closes the inspect dialog and consumes the keyboard event', async () => {
    const view = await readFile(new URL('../../resources/views/logs/index.blade.php', import.meta.url), 'utf8');
    const dialog = view.match(/<x-aeris::modal x-ref="inspectLog"[^>]*>/)?.[0];
    assert.ok(dialog);
    const expression = dialog.match(/x-on:keydown\.escape\.capture\.stop\.prevent="([^"]+)"/)?.[1];
    assert.ok(expression);

    const refs = {inspectLog: {open: true, close() { this.open = false; }}};
    const target = new EventTarget();
    target.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.stopPropagation();
        event.preventDefault();
        runInNewContext(expression, {$refs: refs});
    }, {capture: true});
    const other = new Event('keydown', {cancelable: true});
    other.key = 'Enter';
    target.dispatchEvent(other);
    assert.equal(refs.inspectLog.open, true);
    const escape = new Event('keydown', {cancelable: true});
    escape.key = 'Escape';
    target.dispatchEvent(escape);
    assert.equal(refs.inspectLog.open, false);
    assert.equal(escape.defaultPrevented, true);
});
