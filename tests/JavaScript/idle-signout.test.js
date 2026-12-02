import assert from 'node:assert/strict';
import test from 'node:test';

import { idleState, WARN_MS } from '../../resources/js/idle-signout.js';

const MINUTE = 60 * 1000;

test('a page used recently stays signed in', () => {
    const now = 1_000_000_000;
    assert.equal(idleState(now, now, 30 * MINUTE).state, 'active');
    assert.equal(idleState(now, now - 28 * MINUTE, 30 * MINUTE).state, 'active');
});

test('the last minute before signing out shows the note, with the time left', () => {
    const now = 1_000_000_000;
    const { state, left } = idleState(now, now - (30 * MINUTE - 20_000), 30 * MINUTE);
    assert.equal(state, 'warn');
    assert.equal(left, 20_000);
    assert.equal(idleState(now, now - (30 * MINUTE - WARN_MS), 30 * MINUTE).state, 'warn');
});

test('past the limit it signs out', () => {
    const now = 1_000_000_000;
    assert.deepEqual(idleState(now, now - 30 * MINUTE, 30 * MINUTE), { state: 'out', left: 0 });
    assert.deepEqual(idleState(now, now - 3 * 60 * MINUTE, 30 * MINUTE), { state: 'out', left: 0 });
});

test('a very short limit warns for at most half of it', () => {
    const now = 1_000_000_000;
    assert.equal(idleState(now, now - 10_000, MINUTE).state, 'active');
    assert.equal(idleState(now, now - 40_000, MINUTE).state, 'warn');
});
