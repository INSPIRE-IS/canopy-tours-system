import assert from 'node:assert/strict';
import { afterEach, beforeEach, test } from 'node:test';
import { watchBookingBoard } from '../../resources/js/Pages/Admin/Bookings/bookingBoardRefresh.js';

const settle = () => new Promise(resolve => setImmediate(resolve));
let stop;
let reads;
let reloads;
let confirmed;
let errors;
let expired;

function watch(readVersion, checkNow = false) {
    stop = watchBookingBoard({
        version: '0',
        checkNow,
        readVersion: signal => {
            reads++;
            return readVersion(signal);
        },
        onChange: () => reloads++,
        onUnchanged: () => confirmed++,
        onFailure: () => errors++,
        onSessionExpired: () => expired++,
    });
}

function hide(hidden) {
    document.hidden = hidden;
    document.dispatchEvent(new Event('visibilitychange'));
}

beforeEach(({ mock }) => {
    globalThis.document = Object.assign(new EventTarget(), { hidden: false });
    mock.timers.enable({ apis: ['setTimeout'] });
    reads = reloads = confirmed = errors = expired = 0;
});

afterEach(() => {
    stop?.();
    delete globalThis.document;
});

test('checks only the version every 20 seconds and requests fresh rows only on change', async ({ mock }) => {
    watch(() => reads < 2 ? '0' : 'new-version');
    mock.timers.tick(19999);
    assert.equal(reads, 0);
    mock.timers.tick(1);
    await settle();
    assert.equal(reads, 1);
    assert.equal(reloads, 0);
    mock.timers.tick(20000);
    await settle();
    assert.equal(reloads, 1);
    assert.equal(confirmed, 1);
    stop();
    mock.timers.tick(60000);
    assert.equal(reads, 2);
});

test('a slow response cannot overlap another check or refresh after a form opens', async ({ mock }) => {
    let resolve;
    let signal;
    watch(s => {
        signal = s;
        return new Promise(done => { resolve = done; });
    });
    mock.timers.tick(20000);
    mock.timers.tick(60000);
    assert.equal(reads, 1);
    stop();
    assert.equal(signal.aborted, true);
    resolve('changed');
    await settle();
    assert.equal(reloads, 0);
    watch(() => 'changed', true);
    await settle();
    assert.equal(reloads, 1);
});

test('hidden tabs stop checking, reject stale responses and check immediately on return', async ({ mock }) => {
    let resolve;
    watch(() => reads === 1 ? new Promise(done => { resolve = done; }) : '0');
    mock.timers.tick(20000);
    hide(true);
    mock.timers.tick(60000);
    assert.equal(reads, 1);
    hide(false);
    assert.equal(reads, 2);
    resolve('stale');
    await settle();
    assert.equal(reloads, 0);
    assert.equal(errors, 0);
    stop();
    hide(true);
    hide(false);
    assert.equal(reads, 2);
});

test('network errors and login HTML never count as a successful version check and the next tick retries', async ({ mock }) => {
    watch(() => {
        if (reads === 1) throw new Error('Offline');
        if (reads === 2) return undefined;
        return 'updated';
    });
    for (let n = 0; n < 3; n++) {
        mock.timers.tick(20000);
        await settle();
    }
    assert.equal(errors, 2);
    assert.equal(confirmed, 0);
    assert.equal(reloads, 1);
});

test('a 401 stops checks even after returning to the tab and does not force navigation', async ({ mock }) => {
    watch(async () => { throw { response: { status: 401 } }; }, true);
    await settle();
    hide(true);
    hide(false);
    mock.timers.tick(60000);
    await settle();

    assert.equal(expired, 1);
    assert.equal(reads, 1);
    assert.equal(reloads, 0);
    assert.equal(confirmed, 0);
    assert.equal(errors, 0);
});
