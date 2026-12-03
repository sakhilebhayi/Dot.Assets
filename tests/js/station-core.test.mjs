import assert from 'node:assert/strict';
import { test } from 'node:test';
import { backoffSeconds, buildIndex, buildItem, lookup, newKey, normaliseCode, placeAndChildren, sortVerdicts, todoList } from '../../resources/js/station-core.js';

const assets = [
    { id: 1, n: 'A-100', b: '600900001', r: 'E200AA', d: 'Laptop', l: 10, c: 5, k: 'good', p: 2 },
    { id: 2, n: 'A-101', b: '600900002', r: null, d: 'Desk', l: 11, c: null, k: 'fair', p: 2 },
    { id: 3, n: 'A-102', b: 'A-100', r: null, d: 'Clash', l: 12, c: null, k: 'new', p: 3 },
];

test('a scanner prefix, suffix and control characters are dropped', () => {
    assert.equal(normaliseCode('\u0002  A-100\r\n'), 'A-100');
    assert.equal(normaliseCode(null), '');
    assert.equal(normaliseCode('x'.repeat(500)).length, 120);
});

test('a code is found by number, barcode or RFID tag, whatever its case', () => {
    const index = buildIndex(assets);
    assert.equal(lookup(index, 'a-101')[0].id, 2);
    assert.equal(lookup(index, '600900001')[0].id, 1);
    assert.equal(lookup(index, 'e200aa')[0].id, 1);
    assert.deepEqual(lookup(index, 'nothing'), []);
});

test('a code that two assets carry comes back as two, never a guess', () => {
    const found = lookup(buildIndex(assets), 'A-100');
    assert.deepEqual(found.map((a) => a.id).sort(), [1, 3]);
});

test('a queued item carries a key, the baseline and a clean note', () => {
    const item = buildItem({ project: 7, code: ' A-100 ', outcome: 'present', locationId: '10', condition: 'fair', custodianConfirmed: false, custodianId: '5', notes: '  scratched  ', asset: assets[0], now: new Date('2026-12-04T08:00:00Z') });
    assert.match(item.key, /^[0-9a-f]{32}$/);
    assert.equal(item.code, 'A-100');
    assert.equal(item.location_id, 10);
    assert.equal(item.notes, 'scratched');
    assert.deepEqual(item.baseline, { location_id: 10, custodian_id: 5, condition: 'good' });
    assert.equal(item.verified_at, '2026-12-04T08:00:00.000Z');
    assert.equal(buildItem({ project: 7, code: 'X', outcome: 'unregistered' }).baseline, null);
});

test('two keys are never the same, with or without crypto.randomUUID', () => {
    assert.notEqual(newKey(), newKey());
    const bare = { getRandomValues: (a) => a.fill(7) };
    assert.equal(newKey(bare), '07'.repeat(16));
});

test('the wait between tries doubles and stops at a minute', () => {
    assert.deepEqual([1, 2, 3, 4, 5, 6, 9].map(backoffSeconds), [2, 4, 8, 16, 32, 60, 60]);
});

test('verdicts: done is done, a hiccup is retried, a refusal is kept with its reason', () => {
    const sorted = sortVerdicts([
        { key: 'a', status: 'recorded' },
        { key: 'b', status: 'duplicate' },
        { key: 'c', status: 'rejected', error: 'server_error', message: 'try again' },
        { key: 'd', status: 'rejected', error: 'project_not_running', message: 'closed' },
    ]);
    assert.deepEqual(sorted.done, ['a', 'b']);
    assert.deepEqual(sorted.retry, ['c']);
    assert.deepEqual(sorted.rejected, [{ key: 'd', error: 'project_not_running', message: 'closed' }]);
    assert.deepEqual(sortVerdicts(undefined), { done: [], retry: [], rejected: [] });
});

test('the checklist holds what should be here and is not scanned yet', () => {
    const places = placeAndChildren([{ id: 10, parent: null }, { id: 11, parent: 10 }, { id: 12, parent: 11 }, { id: 13, parent: null }], 10);
    assert.deepEqual([...places].sort(), [10, 11, 12]);
    assert.deepEqual(todoList(assets, { placeIds: places, scanned: new Set([1]) }).map((a) => a.id), [2, 3]);
    assert.deepEqual(todoList(assets, { placeIds: places, departmentId: 3 }).map((a) => a.id), [3]);
    assert.equal(placeAndChildren([], null).size, 0);
});
