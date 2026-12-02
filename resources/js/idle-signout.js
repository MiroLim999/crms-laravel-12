/**
 * Signing out a PC left unused, and forgetting what the browser kept.
 *
 * Signed in (meta crms-idle-minutes): after that many minutes without a click,
 * a key press, the mouse wheel or a touch, in any CRMS tab, the browser signs out and
 * shows the sign-in page, so a record is not left on the screen. A minute
 * before, a note says so; any use keeps the sign-in. Background checks a page
 * makes do not count: only a person using it does. The server enforces the
 * same limit (EnsureSessionIsCurrent), so this is the screen's half of it.
 *
 * Signed out (meta crms-signed-out): the scan files a batch kept in this
 * browser (scan-source.js, IndexedDB) and the tab's own notes are deleted.
 */

/** Shared by every CRMS tab, so working in one keeps the others signed in. Holds only a time. */
export const ACTIVITY_KEY = 'crms.lastActivity';

/** The IndexedDB database scan-source.js keeps batch files in. */
export const BATCH_FILES_DB = 'crms-batch-files';

/** How long before signing out the note shows. */
export const WARN_MS = 60 * 1000;

/**
 * Where a sign-in stands at `now`: 'active', 'warn' (signing out soon) or 'out',
 * with the milliseconds left.
 */
export function idleState(now, lastActivity, idleMs, warnMs = WARN_MS) {
    const left = idleMs - (now - lastActivity);
    if (left <= 0) return { state: 'out', left: 0 };
    if (left <= Math.min(warnMs, idleMs / 2)) return { state: 'warn', left };

    return { state: 'active', left };
}

const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.getAttribute('content') ?? null;

function readShared() {
    try {
        return Number(window.localStorage.getItem(ACTIVITY_KEY)) || 0;
    } catch {
        return 0;
    }
}

function writeShared(time) {
    try {
        window.localStorage.setItem(ACTIVITY_KEY, String(time));
    } catch {
        // Storage can be unavailable in private or locked-down browsers: this tab alone counts.
    }
}

/** Forget what this browser kept for CRMS while signed in. */
export function forgetKeptData() {
    try {
        window.indexedDB?.deleteDatabase(BATCH_FILES_DB);
    } catch {
        // Not available: nothing was kept.
    }
    try {
        window.sessionStorage.clear();
        window.localStorage.removeItem(ACTIVITY_KEY);
    } catch {
        // Storage can be unavailable.
    }
}

function startIdleTimer(minutes) {
    const idleMs = minutes * 60 * 1000;
    let last = Date.now();
    let written = 0;
    let note = null;
    let leaving = false;

    const used = () => {
        last = Date.now();
        // Written at most every few seconds: a moving mouse fires often.
        if (last - written > 5000) {
            written = last;
            writeShared(last);
        }
    };
    used();

    ['pointerdown', 'keydown', 'wheel', 'touchstart', 'input'].forEach((type) => {
        window.addEventListener(type, used, { capture: true, passive: true });
    });
    // A mouse moved across the page counts, but only once in a while.
    let lastMove = 0;
    window.addEventListener('pointermove', () => {
        const now = Date.now();
        if (now - lastMove > 2000) {
            lastMove = now;
            used();
        }
    }, { capture: true, passive: true });
    // Not 'scroll': a page scrolls itself too (a list following the scan's progress).

    const showNote = (left) => {
        if (!note) {
            note = document.createElement('div');
            note.className = 'alert alert-warning shadow d-flex align-items-center gap-2 mb-0';
            note.setAttribute('role', 'status');
            note.setAttribute('aria-live', 'polite');
            Object.assign(note.style, {
                position: 'fixed', insetBlockEnd: '1rem', insetInlineStart: '50%',
                transform: 'translateX(-50%)', zIndex: '2000', maxInlineSize: 'calc(100vw - 2rem)',
            });
            const icon = document.createElement('i');
            icon.className = 'icon-base bx bx-time-five';
            icon.setAttribute('aria-hidden', 'true');
            note.append(icon, document.createElement('span'));
            document.body.append(note);
        }
        const seconds = Math.max(1, Math.ceil(left / 1000));
        note.lastElementChild.textContent = `No one has used CRMS for a while: signing out in ${seconds} s. Move the mouse or press a key to stay signed in.`;
    };

    const hideNote = () => {
        note?.remove();
        note = null;
    };

    const signOut = async () => {
        if (leaving) return;
        leaving = true;
        const body = new FormData();
        body.append('reason', 'idle');
        try {
            await fetch(meta('crms-logout-url'), {
                method: 'POST',
                body,
                credentials: 'same-origin',
                redirect: 'manual',
                headers: {
                    'X-CSRF-TOKEN': meta('csrf-token') ?? '',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
        } catch {
            // Already signed out on the server, or it does not answer: the
            // sign-in page below is shown either way.
        }
        forgetKeptData();
        const login = new URL(meta('crms-login-url') ?? '/login', window.location.href);
        login.searchParams.set('signed_out', 'idle');
        window.location.replace(login.toString());
    };

    const check = () => {
        if (leaving) return;
        const { state, left } = idleState(Date.now(), Math.max(last, readShared()), idleMs);
        if (state === 'out') {
            hideNote();
            signOut();
        } else if (state === 'warn') {
            showNote(left);
        } else {
            hideNote();
        }
    };

    window.setInterval(check, 1000);
    document.addEventListener('visibilitychange', check);
    window.addEventListener('storage', (event) => {
        if (event.key === ACTIVITY_KEY) check();
    });
}

export function initIdleSignout() {
    if (meta('crms-signed-out') === '1') {
        forgetKeptData();

        return;
    }

    const minutes = Number(meta('crms-idle-minutes'));
    if (Number.isFinite(minutes) && minutes > 0 && meta('crms-logout-url')) startIdleTimer(minutes);
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initIdleSignout);
    else initIdleSignout();
}
