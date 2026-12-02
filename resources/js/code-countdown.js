/**
 * The authenticator code page's countdown (`data-code-countdown`): how many
 * seconds the code on the phone has left before the next one, with a bar that
 * empties as it runs out.
 *
 * A code (RFC 6238) lasts 30 seconds, and every step starts when the Unix
 * time is a multiple of 30 s, on the phone and on the CRMS computer alike. So
 * the counter is the time to the next multiple of 30 s, by the clock the
 * server checks codes by (`data-server-time`, in ms), not this browser's:
 * the number turns over when the phone's does, as long as the two clocks agree.
 * Without JavaScript the note keeps its plain text ("A new code every 30 seconds").
 */

/** Seconds a code lasts (RFC 6238, as App\Services\TwoFactor and the phone use). */
export const PERIOD = 30;

/** From this many seconds left, the note says the code is about to change. */
export const SOON = 5;

/** Milliseconds left of the code that `nowMs` (Unix time) is in: 30 000 down to 1. */
export function msLeft(nowMs, period = PERIOD) {
    const length = period * 1000;

    return length - (((nowMs % length) + length) % length);
}

/** The seconds shown: whole seconds, 30 down to 1 (never 0: at 0 the next code has begun). */
export function secondsLeft(nowMs, period = PERIOD) {
    return Math.ceil(msLeft(nowMs, period) / 1000);
}

/** Milliseconds until the shown number next changes: the next whole second of the server's clock. */
export function nextTickDelay(nowMs) {
    return 1000 - (((nowMs % 1000) + 1000) % 1000) + 10;
}

/**
 * How far this browser's clock is ahead of the CRMS computer's (ms to add to
 * `Date.now()` for the server's time).
 *
 * `serverTime` was read when the server built the page, before the browser
 * had it. The scripts run later (a second or more on a slow page), so
 * comparing it with the clock at that moment would leave the counter behind by
 * that long. The browser's own record of when the page began to arrive
 * (`timeOrigin + responseStart`) is the moment to compare it with.
 */
export function clockOffset(serverTime, { now, timeOrigin, responseStart } = {}) {
    if (!Number.isFinite(serverTime) || serverTime <= 0) return 0;
    if (Number.isFinite(timeOrigin) && Number.isFinite(responseStart) && responseStart > 0) {
        return serverTime - (timeOrigin + responseStart);
    }

    return serverTime - now;
}

function pageTiming() {
    const navigation = typeof performance !== 'undefined' && performance.getEntriesByType
        ? performance.getEntriesByType('navigation')[0]
        : null;

    return {
        now: Date.now(),
        timeOrigin: typeof performance !== 'undefined' ? performance.timeOrigin : NaN,
        responseStart: navigation?.responseStart ?? NaN,
    };
}

export function initCodeCountdown(root = document) {
    const note = root.querySelector('[data-code-countdown]');
    if (!note) return;

    const offset = clockOffset(Number(note.dataset.serverTime), pageTiming());
    const serverNow = () => Date.now() + offset;

    const text = note.querySelector('[data-code-countdown-text]');
    const bar = note.querySelector('[data-code-countdown-bar]');
    note.querySelector('[data-code-countdown-meter]')?.removeAttribute('hidden');

    let barStep = null;
    let timer = null;

    // The bar is one animation for the whole code, from where the code is now
    // to empty exactly when it ends, so it never lags the number.
    const runBar = (now) => {
        if (!bar) return;
        const left = msLeft(now);
        bar.style.transition = 'none';
        bar.style.inlineSize = `${(left / (PERIOD * 1000)) * 100}%`;
        void bar.offsetWidth; // let the browser see the start before animating
        bar.style.transition = `inline-size ${left}ms linear`;
        bar.style.inlineSize = '0%';
    };

    const tick = () => {
        window.clearTimeout(timer);
        const now = serverNow();
        const left = secondsLeft(now);
        const soon = left <= SOON;

        if (text) {
            text.textContent = soon
                ? `New code in ${left} s: if yours is about to change, wait for the next one.`
                : `New code in ${left} s. Each code works once.`;
        }
        note.classList.toggle('is-soon', soon);

        const step = Math.floor(now / (PERIOD * 1000));
        if (step !== barStep) {
            barStep = step;
            runBar(now);
        }

        // Next at the turn of the next whole second, not on a fixed beat.
        timer = window.setTimeout(tick, nextTickDelay(now));
    };

    tick();
    // A tab shown again: the number and the bar start from the clock, not from where they were left.
    document.addEventListener?.('visibilitychange', () => {
        barStep = null;
        tick();
    });
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => initCodeCountdown());
    else initCodeCountdown();
}
