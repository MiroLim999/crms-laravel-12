import assert from 'node:assert/strict';
import test from 'node:test';

import {
    clockOffset,
    msLeft,
    nextTickDelay,
    PERIOD,
    secondsLeft,
} from '../../resources/js/code-countdown.js';

test('a code starting now has the whole period left', () => {
    assert.equal(secondsLeft(30 * 1000 * 1000), PERIOD);
    assert.equal(secondsLeft(0), 30);
});

test('it counts down with the clock, as the phone does', () => {
    const start = 1_764_590_400_000; // a whole 30-second step
    assert.equal(start % 30_000, 0);
    assert.equal(secondsLeft(start + 1_000), 29);
    assert.equal(secondsLeft(start + 12_400), 18);
    assert.equal(secondsLeft(start + 29_999), 1);
    assert.equal(secondsLeft(start + 30_000), 30);
});

test('the milliseconds left run from a full period down to 1, and start over', () => {
    const start = 1_764_590_400_000;
    assert.equal(msLeft(start), 30_000);
    assert.equal(msLeft(start + 12_400), 17_600);
    assert.equal(msLeft(start + 29_999), 1);
    assert.equal(msLeft(start + 30_000), 30_000);
});

test('the number turns over just after each whole second of the clock', () => {
    const start = 1_764_590_400_000;
    // 400 ms into a second: 600 ms to the turn, plus a hair so it is past it.
    assert.equal(nextTickDelay(start + 400), 610);
    // Exactly on a turn: a whole second to the next.
    assert.equal(nextTickDelay(start), 1010);
    // And at that moment the shown number has changed.
    assert.equal(secondsLeft(start + 400 + 610), 29);
    assert.equal(secondsLeft(start + 400), 30);
});

test('the clock offset is taken when the page began to arrive, not when its scripts ran', () => {
    // Same computer, so the clocks agree: the server read 10 000 100 ms (just before
    // sending), the browser's first byte came 100 ms after the page was asked for.
    const timing = { timeOrigin: 10_000_000, responseStart: 120, now: 10_002_500 };
    assert.equal(clockOffset(10_000_100, timing), -20);
    // The scripts ran 2.4 s later: comparing with that moment would say -2 400 ms.
    assert.equal(clockOffset(10_000_100, { now: timing.now }), -2_400);
});

test('a server clock that really differs is followed', () => {
    // Another computer on the office network, whose clock is 3 s ahead.
    assert.equal(clockOffset(10_003_100, { timeOrigin: 10_000_000, responseStart: 120, now: 10_002_500 }), 2_980);
});

test('no server time means no offset', () => {
    assert.equal(clockOffset(NaN, { now: 1 }), 0);
    assert.equal(clockOffset(0, { now: 1 }), 0);
});

test('never 0 and never more than the period', () => {
    for (let ms = 0; ms < 61_000; ms += 250) {
        const left = secondsLeft(1_764_590_400_000 + ms);
        assert.ok(left >= 1 && left <= PERIOD, `${ms}: ${left}`);
    }
});
