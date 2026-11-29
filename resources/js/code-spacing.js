/**
 * Authenticator code boxes (`data-code-spacing`) write the 6 digits as the app
 * shows them, "123 456": the space is added while typing or pasting, and
 * anything that is not a digit is dropped. The server ignores the space.
 */
const DIGITS = 6;
const GROUP = 3;

/** "1234" -> "123 4"; "123 456789" -> "123 456"; "12 " -> "12". */
export function formatCode(value) {
    const digits = String(value ?? '').replace(/\D+/g, '').slice(0, DIGITS);

    return digits.length > GROUP ? `${digits.slice(0, GROUP)} ${digits.slice(GROUP)}` : digits;
}

/** Where the caret goes in `formatted` so that `digitsBefore` digits stay to its left. */
export function caretAfterDigits(formatted, digitsBefore) {
    let seen = 0;
    for (let i = 0; i < formatted.length; i += 1) {
        if (seen === digitsBefore) return i;
        if (/\d/.test(formatted[i])) seen += 1;
    }

    return formatted.length;
}

if (typeof document !== 'undefined') {
    document.addEventListener('input', (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.matches('[data-code-spacing]')) return;

        const caret = input.selectionStart ?? input.value.length;
        const digitsBefore = input.value.slice(0, caret).replace(/\D+/g, '').length;
        const formatted = formatCode(input.value);
        if (formatted === input.value) return;

        input.value = formatted;
        const at = caretAfterDigits(formatted, Math.min(digitsBefore, DIGITS));
        input.setSelectionRange(at, at);
    });
}
